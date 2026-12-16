<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Data\SriManifestScan;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Exceptions\SriRobotObjectNotFound;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use Illuminate\Support\Carbon;
use JsonException;

/**
 * Reconciliación de un run contra los objetos que publica el robot en S3.
 *
 * El robot no envía callback: la fuente de verdad es su manifiesto. Por cada
 * período se valida el manifiesto, se localizan el TXT y el JSON de claves, se
 * calcula su SHA-256 y se registran en `sri_sync_run_files`.
 *
 * Si todavía no hay manifiesto, el run sigue en `invoking`. Cuando aparece al
 * menos uno, pasa a `downloading`. Solo cuando todos los períodos y archivos
 * están disponibles y válidos pasa a `parsing`, que es el estado que consumirá
 * el parser de F2-06.
 */
final readonly class ReconcileSriRun
{
    private string $environment;

    public function __construct(
        private SriRobotObjectStore $store,
        string $environment,
    ) {
        $this->environment = strtolower(trim($environment));
    }

    public function handle(SriSyncRun $run, bool $allowManual = false): SriSyncRun
    {
        if (! $run->isActive() || $run->status === SriSyncRunStatus::Queued) {
            return $run;
        }

        $company = $run->company()->firstOrFail();
        $periods = $this->periods($run);

        if ($periods === []) {
            return $run;
        }

        $manifestsFound = false;
        $allComplete = true;
        $manifestEventId = null;
        $manifestGeneratedAt = null;

        foreach ($periods as $period) {
            $path = new SriRobotObjectPath($this->environment, $company->ruc, $period);
            $manifestKey = $path->manifest();

            if (! $this->store->exists($manifestKey)) {
                $allComplete = false;

                continue;
            }

            $manifestsFound = true;
            $manifest = $this->readManifest($run, $manifestKey);

            if ($manifest === null) {
                $allComplete = false;

                continue;
            }

            $data = $manifest['data'];

            // El robot reescribe el manifiesto del período al terminar cada
            // ejecución y fusiona la lista anterior. Que `generadoEn` sea
            // reciente no prueba que la publicación sea de este run: una
            // corrida de emitidos que termina ahora deja `descargas` intacta y
            // `ejecucion` con datos de emitidos. La atribución por run/evento
            // y el estado de la corrida son lo que cierra el período.
            $scan = SriManifestScan::from($data);

            if (! $this->manifestIsFresh($scan, $run)) {
                $allComplete = false;

                continue;
            }

            // Una corrida que terminó con fallos no deja el período completo:
            // el robot pudo publicar solo parte de los tipos descargados.
            if (! $scan->isComplete()) {
                $allComplete = false;

                continue;
            }

            // Un manifiesto de una ejecución manual del robot no se consume
            // automáticamente en un run de Autotributo: queda para auditoría.
            if ($scan->origen === 'manual' && ! $allowManual) {
                $allComplete = false;

                continue;
            }

            // Si el manifiesto declara un event_id, debe coincidir con el del run.
            // Si no coincide, es de otra ejecución y no se reutiliza.
            $manifestEvent = $scan->eventId;

            if (is_string($manifestEvent) && $manifestEvent !== ''
                && is_string($run->callback_event_id) && $run->callback_event_id !== ''
                && $manifestEvent !== $run->callback_event_id) {
                $allComplete = false;

                continue;
            }

            $generatedAt = $data['generadoEn'] ?? null;

            if (! $this->manifestMatches($data, $company->ruc, $period)) {
                $this->recordFile(
                    $run,
                    $manifestKey,
                    null,
                    SriSyncRunFileStatus::Invalid,
                    $manifest['checksum'],
                    'El manifiesto no corresponde a la empresa, ambiente o período del run.',
                );
                $allComplete = false;

                continue;
            }

            $this->recordFile(
                $run,
                $manifestKey,
                null,
                SriSyncRunFileStatus::Available,
                $manifest['checksum'],
            );

            if (is_string($manifestEvent) && $manifestEvent !== '') {
                $manifestEventId = $manifestEvent;
            }

            if (is_string($generatedAt) && $generatedAt !== '') {
                try {
                    $candidate = new \DateTimeImmutable($generatedAt);

                    if ($manifestGeneratedAt === null || $candidate > $manifestGeneratedAt) {
                        $manifestGeneratedAt = $candidate;
                    }
                } catch (\Throwable) {
                }
            }

            $manifestFlow = $run->flow;
            // `descargas` reúne los recibidos y `emitidas.descargas` los
            // emitidos; el manifiesto mezcla ambos flujos. Un run emitido que
            // leyera `descargas` registraba los XML de recibidos y terminaba
            // sin importar comprobantes emitidos.
            if ($manifestFlow === SriSyncFlow::Issued) {
                // Una lista vacía de emitidos es válida: el robot terminó sin
                // comprobantes emitidos y el cierre lo resuelve la recuperación
                // con `no_documents`. Solo falta el bloque si no viene.
                $block = $data['emitidas'] ?? null;
                $issuedEntries = is_array($block) && is_array($block['descargas'] ?? null)
                    ? $scan->emitidas()
                    : null;

                if ($issuedEntries === null) {
                    $this->recordFile(
                        $run,
                        $manifestKey,
                        null,
                        SriSyncRunFileStatus::Invalid,
                        $manifest['checksum'],
                        'El manifiesto no tiene una lista de descargas válida.',
                    );
                    $allComplete = false;

                    continue;
                }

                $entries = $issuedEntries;
            } else {
                $entries = $data['descargas'] ?? null;
            }

            if (! is_array($entries)) {
                $this->recordFile(
                    $run,
                    $manifestKey,
                    null,
                    SriSyncRunFileStatus::Invalid,
                    $manifest['checksum'],
                    'El manifiesto no tiene una lista de descargas válida.',
                );
                $allComplete = false;

                continue;
            }

            $periodComplete = true;

            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    $periodComplete = false;

                    continue;
                }

                $type = $this->documentType($entry);

                if ($type === null) {
                    $periodComplete = false;

                    continue;
                }

                $issuedStatus = $manifestFlow === SriSyncFlow::Issued
                    ? $this->issuedStatus($entry)
                    : null;

                if ($manifestFlow === SriSyncFlow::Issued && $issuedStatus === null) {
                    $periodComplete = false;

                    continue;
                }

                $txtKey = $path->textReport($type, $manifestFlow, $issuedStatus);
                $txtOk = $this->reconcileText($run, $txtKey, $type, $entry);
                $keysOk = $this->reconcileKeys(
                    $run,
                    $path->accessKeys($type, $manifestFlow, $issuedStatus),
                    $type,
                    $company->ruc,
                    $period,
                    $txtKey,
                    $manifestFlow,
                    $issuedStatus,
                );

                $periodComplete = $periodComplete && $txtOk && $keysOk;

                if ($manifestFlow === SriSyncFlow::Issued && $issuedStatus !== null) {
                    $ridesOk = $this->reconcileRides($run, $path, $type, $issuedStatus, $entry);
                    $periodComplete = $periodComplete && $txtOk && $keysOk;

                    if (! $ridesOk) {
                        // RIDE incompleto no bloquea la importación del resumen,
                        // pero deja el archivo visible como faltante en el run.
                    }
                }
            }

            $allComplete = $allComplete && $periodComplete;
        }

        if ($manifestsFound && $run->status === SriSyncRunStatus::Invoking) {
            $run->transitionTo(SriSyncRunStatus::Downloading);
        }

        if ($manifestsFound && $allComplete && $run->status->canTransitionTo(SriSyncRunStatus::Parsing)) {
            if (is_string($manifestEventId)) {
                $run->manifest_event_id = $manifestEventId;
            }

            if ($manifestGeneratedAt instanceof \DateTimeInterface) {
                $run->manifest_generated_at = Carbon::instance($manifestGeneratedAt);
            }

            $run->transitionTo(SriSyncRunStatus::Parsing);
        }

        return $run->refresh();
    }

    /**
     * @return array{data: array<string, mixed>, checksum: string}|null
     */
    private function readManifest(SriSyncRun $run, string $key): ?array
    {
        try {
            $contents = $this->store->read($key);
        } catch (SriRobotObjectNotFound) {
            $this->recordFile($run, $key, null, SriSyncRunFileStatus::Missing, null, 'El manifiesto no existe en S3.');

            return null;
        }

        $checksum = hash('sha256', $contents);

        try {
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->recordFile(
                $run,
                $key,
                null,
                SriSyncRunFileStatus::Invalid,
                $checksum,
                'El manifiesto no contiene JSON válido.',
            );

            return null;
        }

        if (! is_array($data)) {
            $this->recordFile(
                $run,
                $key,
                null,
                SriSyncRunFileStatus::Invalid,
                $checksum,
                'El manifiesto no contiene un objeto JSON.',
            );

            return null;
        }

        return ['data' => $data, 'checksum' => $checksum];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function reconcileText(
        SriSyncRun $run,
        string $key,
        SriDocumentType $type,
        array $entry,
    ): bool {
        try {
            $contents = $this->store->read($key);
        } catch (SriRobotObjectNotFound) {
            $this->recordFile($run, $key, $type, SriSyncRunFileStatus::Missing, null, 'El TXT no existe en S3.');

            return false;
        }

        $bytes = $entry['bytes'] ?? null;

        if (is_int($bytes) && $bytes >= 0 && $bytes !== strlen($contents)) {
            $this->recordFile(
                $run,
                $key,
                $type,
                SriSyncRunFileStatus::Invalid,
                hash('sha256', $contents),
                "El manifiesto declara {$bytes} bytes para el TXT, pero el archivo tiene ".strlen($contents).' bytes.',
            );

            return false;
        }

        $this->recordFile(
            $run,
            $key,
            $type,
            SriSyncRunFileStatus::Available,
            hash('sha256', $contents),
        );

        return true;
    }

    private function reconcileKeys(
        SriSyncRun $run,
        string $key,
        SriDocumentType $type,
        string $ruc,
        string $period,
        string $txtKey,
        SriSyncFlow $flow = SriSyncFlow::Received,
        ?SriIssuedStatus $issuedStatus = null,
    ): bool {
        try {
            $contents = $this->store->read($key);
        } catch (SriRobotObjectNotFound) {
            $this->recordFile($run, $key, $type, SriSyncRunFileStatus::Missing, null, 'El JSON de claves no existe en S3.');

            return false;
        }

        $checksum = hash('sha256', $contents);

        try {
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->recordFile(
                $run,
                $key,
                $type,
                SriSyncRunFileStatus::Invalid,
                $checksum,
                'El JSON de claves no contiene JSON válido.',
            );

            return false;
        }

        if (! is_array($data)) {
            $this->recordFile(
                $run,
                $key,
                $type,
                SriSyncRunFileStatus::Invalid,
                $checksum,
                'El JSON de claves no contiene un objeto JSON.',
            );

            return false;
        }

        $total = $data['total'] ?? null;
        $keys = $data['clavesAcceso'] ?? null;
        $expectedFile = basename($txtKey);

        if (
            ! is_int($total)
            || ! is_array($keys)
            || $total !== count($keys)
            || strtolower((string) ($data['ambiente'] ?? '')) !== $this->environment
            || ($data['ruc'] ?? null) !== $ruc
            || ($data['periodo'] ?? null) !== $period
            || ($data['tipo'] ?? null) !== $type->value
            || ($data['archivo'] ?? null) !== $expectedFile
            || ($flow === SriSyncFlow::Issued
                && (($data['flujo'] ?? null) !== 'emitidos'
                    || ($data['estado'] ?? null) !== $issuedStatus?->value))
        ) {
            $this->recordFile(
                $run,
                $key,
                $type,
                SriSyncRunFileStatus::Invalid,
                $checksum,
                'El JSON de claves no coincide con el manifiesto del robot.',
            );

            return false;
        }

        $this->recordFile(
            $run,
            $key,
            $type,
            SriSyncRunFileStatus::Available,
            $checksum,
        );

        return true;
    }

    /**
     * Verifica que las rutas RIDE del manifiesto apunten al layout esperado y
     * registra cada PDF en el run. Su ausencia no impide importar el resumen.
     *
     * @param  array<string, mixed>  $entry
     */
    private function reconcileRides(
        SriSyncRun $run,
        SriRobotObjectPath $path,
        SriDocumentType $type,
        SriIssuedStatus $status,
        array $entry,
    ): bool {
        $routes = $entry['rutasRide'] ?? null;
        $totalRides = $entry['totalRides'] ?? null;

        if (! is_array($routes) || ! is_int($totalRides)) {
            return false;
        }

        $expected = [];

        foreach ($routes as $route) {
            if (! is_string($route) || ! preg_match('/\/(\d{49})\.pdf$/', $route, $matches)) {
                return false;
            }

            $expected[$path->ride($type, $status, $matches[1])] = true;
        }

        if ($totalRides !== count($expected)) {
            return false;
        }

        $existingFiles = $run->files()
            ->whereIn('s3_key', array_keys($expected))
            ->get(['s3_key', 'status'])
            ->keyBy('s3_key');

        $pending = array_values(array_filter(
            array_keys($expected),
            static fn (string $key): bool => $existingFiles->get($key)?->status !== SriSyncRunFileStatus::Available,
        ));

        if ($pending === []) {
            return true;
        }

        // Un LIST por directorio reemplaza cientos de HEAD por PDF. En un mes
        // con ~600 RIDEs los `exists()` en serie superaban el timeout del job
        // y el run quedaba estancado en `downloading` hasta el siguiente
        // reintento.
        $listed = $this->store->keys($path->rideDirectory($type, $status).'/');
        $available = array_fill_keys($listed, true);
        $complete = true;

        foreach ($pending as $key) {
            $exists = isset($available[$key]);
            $this->recordFile(
                $run,
                $key,
                $type,
                $exists ? SriSyncRunFileStatus::Available : SriSyncRunFileStatus::Missing,
                null,
                $exists ? null : 'El RIDE no existe en S3.',
            );
            $complete = $complete && $exists;
        }

        return $complete;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function documentType(array $entry): ?SriDocumentType
    {
        $code = $entry['tipo'] ?? null;

        return is_string($code) ? SriDocumentType::tryFrom($code) : null;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function issuedStatus(array $entry): ?SriIssuedStatus
    {
        $code = $entry['estado'] ?? null;

        return is_string($code) ? SriIssuedStatus::tryFrom($code) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function manifestMatches(array $data, string $ruc, string $period): bool
    {
        return strtolower((string) ($data['ambiente'] ?? '')) === $this->environment
            && ($data['ruc'] ?? null) === $ruc
            && ($data['periodo'] ?? null) === $period;
    }

    /**
     * Un manifiesto solo es válido para este run si pertenece a su ejecución
     * (por `run_id` o `event_id`), o si fue generado después de que se invocara
     * el robot cuando el manifiesto no trae identidad de ejecución (contrato
     * v1), con una tolerancia de 5 minutos por el desfase de reloj app/Lambda.
     *
     * No alcanza con que `generadoEn` sea reciente: una corrida de emitidos
     * reescribe el manifiesto del mismo período y actualiza `generadoEn` sin
     * tocar la lista de recibidos. La atribución por ejecución es la que
     * impide que ese manifiesto se tome como publicación de este run.
     */
    private function manifestIsFresh(SriManifestScan $scan, SriSyncRun $run): bool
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
        $periods = $run->getAttribute('periods');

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

    private function recordFile(
        SriSyncRun $run,
        string $key,
        ?SriDocumentType $type,
        SriSyncRunFileStatus $status,
        ?string $checksum = null,
        ?string $error = null,
    ): void {
        SriSyncRunFile::query()->updateOrCreate(
            [
                'run_id' => $run->id,
                's3_key' => $key,
            ],
            [
                'file_name' => basename($key),
                'checksum' => $checksum,
                'document_type' => $type?->value,
                'status' => $status,
                'error_message' => $error,
                'processed_at' => null,
            ],
        );
    }
}
