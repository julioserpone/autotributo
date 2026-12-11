<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Contracts\SriXmlRecovery;
use App\Domain\Sri\Data\SriManifestScan;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use Throwable;

/**
 * Recupera desde S3 un run cuyo callback no llegó.
 *
 * Sirve cuando la URL del callback estaba caída: el robot terminó y publicó
 * los archivos, pero no hubo evento que moviera el run. La recuperación solo
 * actúa si el período está verificado en el bucket y el robot ya dejó al menos
 * un TXT o un XML:
 *
 * - `invoking` → `downloading` → `parsing` cuando hay lote y manifiesto.
 * - Si el robot publicó los XML pero no un TXT/JSON de claves válidos, el
 *   paquete se importa con los XML y el run también pasa a `parsing`.
 * - Si el robot terminó sin comprobantes (`sin_datos`, sin fallos), el run se
 *   cierra en `failed` con `error_code=no_documents` y `totals.found = 0`:
 *   no es un fallo técnico, pero tampoco hay nada que importar.
 *
 * No importa comprobantes: deja el run listo para `ImportSriRun`.
 */
final readonly class RecoverSriRunFromS3
{
    public function __construct(
        private SriRobotObjectStore $store,
        private SriXmlRecovery $recovery,
        private ReconcileSriRun $reconcile,
        private string $environment,
    ) {}

    public function handle(SriSyncRun $run, bool $allowManual = false): SriSyncRun
    {
        // Un run en `parsing` ya tiene lote publicado; se deja tal cual.
        if (! in_array($run->status, [SriSyncRunStatus::Invoking, SriSyncRunStatus::Downloading], true)) {
            return $run;
        }

        $verified = $this->recovery->discover($run);

        if ($verified && $run->status === SriSyncRunStatus::Invoking) {
            $run->transitionTo(SriSyncRunStatus::Downloading);
        }

        if ($run->status !== SriSyncRunStatus::Downloading) {
            return $run->refresh();
        }

        // Reconciliar valida el manifiesto y el lote del período; da igual que
        // ya haya archivos registrados por la recuperación.
        $run = $this->reconcile->handle($run, $allowManual);

        // El robot puede publicar los XML de todos los períodos y, aun así,
        // dejar el TXT o el JSON de claves vacíos (el portal devolvió el
        // listado sin claves). Los XML ya están verificados contra el
        // manifiesto, así que el paquete se puede importar igual: el run no
        // debe esperar hasta que `ResolveStaleSriRun` lo cierre por timeout.
        if ($run->status === SriSyncRunStatus::Downloading
            && $this->hasXmlFiles($run)
            && $this->allPeriodsPublished($run)
            && $run->status->canTransitionTo(SriSyncRunStatus::Parsing)) {
            $run->transitionTo(SriSyncRunStatus::Parsing);
        }

        // El robot terminó sin comprobantes: el run no tiene lote ni nada que
        // interpretar, así que se cierra con `no_documents`.
        if ($run->status === SriSyncRunStatus::Parsing && $this->manifestReportsNothing($run)) {
            return $this->closeEmpty($run);
        }

        // Con archivos el run ya tiene lote: sigue el flujo de importación.
        if ($this->hasFiles($run)) {
            return $run;
        }

        return $this->closeEmpty($run);
    }

    /**
     * El robot terminó el período sin comprobantes: no hay TXT que interpretar
     * ni XML que importar. El run se cierra con un error de negocio (no un
     * fallo técnico) para que no se quede activo para siempre.
     */
    private function closeEmpty(SriSyncRun $run): SriSyncRun
    {
        // Solo se cierra cuando el manifiesto del período dice que no hay
        // comprobantes; sin manifiesto, el robot aún no terminó y el run sigue.
        if (! $this->manifestReportsNothing($run)) {
            return $run;
        }

        $totals = $run->totals ?? [];
        $run->totals = [
            'found' => 0,
            'imported' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'from_s3' => 0,
            'from_sri' => 0,
            ...$totals,
        ];
        $run->error_code = 'no_documents';
        $run->error_message = $run->flow === SriSyncFlow::Issued
            ? 'El robot no encontró comprobantes emitidos para el período consultado.'
            : 'El robot no encontró comprobantes recibidos para el período consultado.';
        $run->transitionTo(SriSyncRunStatus::Failed);

        return $run->refresh();
    }

    private function hasFiles(SriSyncRun $run): bool
    {
        return $run->files()
            ->whereIn('status', [SriSyncRunFileStatus::Available, SriSyncRunFileStatus::Processed])
            ->exists();
    }

    private function hasXmlFiles(SriSyncRun $run): bool
    {
        // Solo los runs recibidos tienen XML en el bucket del robot.
        if ($run->flow === SriSyncFlow::Issued) {
            return false;
        }

        return $run->files()
            ->whereIn('status', [SriSyncRunFileStatus::Available, SriSyncRunFileStatus::Processed])
            ->where('s3_key', 'like', '%-xml/%')
            ->exists();
    }

    /**
     * El robot terminó todos los períodos del run: cada uno tiene un
     * manifiesto del ambiente, RUC y período correctos. Evita importar un
     * paquete a medias cuando el robot todavía está descargando otro mes.
     */
    private function allPeriodsPublished(SriSyncRun $run): bool
    {
        $ruc = (string) $run->company()->firstOrFail()->ruc;
        $periods = $this->periods($run);

        if ($periods === []) {
            return false;
        }

        foreach ($periods as $period) {
            $key = (new SriRobotObjectPath($this->environment, $ruc, $period))->manifest();

            try {
                if (! $this->store->exists($key)) {
                    return false;
                }

                $data = json_decode($this->store->read($key), true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return false;
            }

            if (! is_array($data)
                || strtolower((string) ($data['ambiente'] ?? '')) !== $this->environment
                || (string) ($data['ruc'] ?? '') !== $ruc
                || (string) ($data['periodo'] ?? '') !== $period) {
                return false;
            }
        }

        return true;
    }

    /**
     * El manifiesto publica la ejecución de este run o, si no trae identidad
     * de ejecución (contrato v1), es posterior a su invocación.
     */
    private function manifestBelongsTo(SriManifestScan $scan, SriSyncRun $run): bool
    {
        return match ($scan->belongsTo($run)) {
            true => true,
            false => false,
            null => $scan->isRecent($run),
        };
    }

    /**
     * @return list<string>
     */
    private function periods(SriSyncRun $run): array
    {
        $periods = $run->periods;

        if (is_array($periods) && $periods !== []) {
            return array_values(array_map(
                static fn (mixed $period): string => (string) $period,
                $periods,
            ));
        }

        $cursor = $run->date_from->toImmutable()->startOfMonth();
        $last = $run->date_to->toImmutable()->startOfMonth();
        $periods = [];

        while ($cursor->lessThanOrEqualTo($last)) {
            $periods[] = $cursor->format('Y-m');
            $cursor = $cursor->addMonth();
        }

        return $periods;
    }

    /**
     * Lee el manifiesto de cada período del run: solo se cierra como vacío
     * cuando el del último período es válido y no declara descargas. Un
     * manifiesto ausente o ilegible se considera «no terminado», no vacío.
     */
    private function manifestReportsNothing(SriSyncRun $run): bool
    {
        $ruc = (string) $run->company()->firstOrFail()->ruc;
        $periods = array_values(array_filter(
            array_map(static fn (mixed $period): string => (string) $period, $run->periods ?? []),
            static fn (string $period): bool => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1,
        ));
        $period = $periods === [] ? '' : (string) end($periods);

        if ($period === '') {
            return false;
        }

        $key = (new SriRobotObjectPath($this->environment, $ruc, $period))->manifest();

        try {
            if (! $this->store->exists($key)) {
                return false;
            }

            $data = json_decode($this->store->read($key), true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($data)
                || strtolower((string) ($data['ambiente'] ?? '')) !== $this->environment
                || (string) ($data['ruc'] ?? '') !== $ruc
                || (string) ($data['periodo'] ?? '') !== $period) {
                return false;
            }

            // Un `descargas: []` de otro run o de una corrida que cerró con
            // fallos no significa que el robot no encontró comprobantes: puede
            // ser un manifiesto reescrito por otra ejecución del período. Solo
            // se cierra como vacío si la publicación es de este run y terminó
            // completa.
            $scan = SriManifestScan::from($data);

            if (! $this->manifestBelongsTo($scan, $run)) {
                return false;
            }

            // El manifiesto mezcla flujos y su raíz se reescribe en cada
            // corrida. Si el bloque del flujo del run no viene en el objeto
            // (`descargas` para recibidos, `emitidas.descargas` para emitidos),
            // el robot no publicó nada de este flujo: no se puede afirmar que
            // terminó sin comprobantes. Leer el bloque del otro flujo hacía que
            // un run de emitidos se cerrara como `no_documents` por los
            // recibidos (o al revés).
            $block = $run->flow === SriSyncFlow::Issued ? $data['emitidas'] : $data['descargas'];

            if ($run->flow === SriSyncFlow::Issued
                ? ! is_array($block) || ! is_array($block['descargas'] ?? null)
                : ! is_array($block)) {
                return false;
            }

            $entries = $run->flow === SriSyncFlow::Issued ? $scan->emitidas() : $scan->descargas();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }

        return $entries === [];
    }
}
