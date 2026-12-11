<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ComputePeriodAggregates;
use App\Domain\Fiscal\Actions\DetectFiscalRisks;
use App\Domain\Fiscal\Jobs\RecomputeSriRunAggregatesJob;
use App\Domain\Sri\Data\SriChunkImportResult;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use Throwable;

/**
 * Cierra un run de sincronización basándose en el resultado acumulado o en
 * los registros de comprobantes en `sri_sync_run_files`.
 */
final readonly class FinalizeSriRun
{
    public function handle(
        SriSyncRun $run,
        ?SriChunkImportResult $result = null,
        string $failureCode = 'import_failed',
        string $failureMessage = 'No fue posible importar ningún comprobante del run.',
    ): SriSyncRun {
        if ($run->status->isFinal()) {
            return $run;
        }

        // Segunda pasada: los XML que llegaron a S3 después de que su bloque
        // de importación ya había corrido quedaban como `available` sin
        // importarse. Antes de cerrar, se reconcilia contra S3 y se importan
        // esos archivos para que no se pierdan ni queden sin resultado. Es
        // best-effort: si S3 no está disponible (p. ej. en tests), se omite.
        if ($run->flow === SriSyncFlow::Received
            && ($run->status === SriSyncRunStatus::Parsing || $run->status === SriSyncRunStatus::Downloading)) {
            try {
                $reconcile = app(ReconcileSriRun::class);
                $run = $reconcile->handle($run);

                if ($run->status === SriSyncRunStatus::Parsing) {
                    $this->importLateFiles($run, app(ImportSriKeys::class));
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($run->status->isFinal()) {
            return $run->refresh();
        }

        if ($run->status !== SriSyncRunStatus::Parsing) {
            return $run->refresh();
        }

        if ($result === null) {
            $result = $this->aggregateFromFiles($run);
        }

        $expected = (int) ($run->totals['found'] ?? 0);
        $missing = max(0, $expected - $result->found);
        $failed = $result->failed + $missing;

        $totals = [
            'found' => max($expected, $result->found),
            'imported' => $result->imported,
            'updated' => $result->updated,
            'skipped' => $result->skipped,
            'failed' => $failed,
            'from_s3' => $result->fromS3,
            'from_sri' => $result->fromSri,
        ];

        $status = match (true) {
            $failed === 0 => SriSyncRunStatus::Completed,
            $result->stored() > 0 => SriSyncRunStatus::Partial,
            default => SriSyncRunStatus::Failed,
        };

        $run->totals = $totals;

        if ($status === SriSyncRunStatus::Failed) {
            $run->error_code = $failureCode;
            $run->error_message = $failureMessage;
        } elseif ($status === SriSyncRunStatus::Partial) {
            $run->error_code = 'partial_import';
            $run->error_message = sprintf(
                '%d comprobante(s) no se pudieron importar.',
                $failed,
            );
        } else {
            $run->error_code = null;
            $run->error_message = null;
        }

        $run->transitionTo($status);

        if ($status === SriSyncRunStatus::Completed || $status === SriSyncRunStatus::Partial) {
            $company = Company::query()->find($run->company_id);

            if ($company instanceof Company) {
                try {
                    app(DetectFiscalRisks::class)->handle($company);
                } catch (Throwable $exception) {
                    report($exception);
                }

                try {
                    $this->recomputeAggregates($run, $company);
                } catch (Throwable $exception) {
                    // Los períodos ya guardaron su estado; encolar el recálculo
                    // permite reintentarlo sin volver a importar el run.
                    report($exception);
                    $this->queueAggregationRetry($run);
                }
            }
        }

        return $run->refresh();
    }

    /**
     * Conserva el progreso persistido cuando el job de cierre agota sus
     * reintentos. No consulta S3 ni vuelve a importar archivos.
     */
    public function failFromPersistedFiles(
        SriSyncRun $run,
        string $failureCode,
        string $failureMessage,
    ): SriSyncRun {
        if ($run->status->isFinal() || $run->status !== SriSyncRunStatus::Parsing) {
            return $run;
        }

        $result = $this->aggregateFromFiles($run);
        $expected = (int) ($run->totals['found'] ?? 0);

        $run->totals = [
            'found' => max($expected, $result->found),
            'imported' => $result->imported,
            'updated' => $result->updated,
            'skipped' => $result->skipped,
            'failed' => $result->failed + max(0, $expected - $result->found),
            'from_s3' => $result->fromS3,
            'from_sri' => $result->fromSri,
        ];
        $run->error_code = $failureCode;
        $run->error_message = $failureMessage;
        $run->transitionTo(SriSyncRunStatus::Failed);

        return $run->refresh();
    }

    /**
     * Recalcula los agregados de todos los meses cubiertos por el run.
     *
     * Ya no es silencioso (F5-07d): cada período guarda su propio
     * `aggregation_status`/`aggregation_error` y el fallo queda además en el
     * log. Un error de agregación no cambia el veredicto del run, que solo
     * describe la importación.
     */
    private function recomputeAggregates(SriSyncRun $run, Company $company): void
    {
        $compute = app(ComputePeriodAggregates::class);

        $cursor = $run->date_from->copy()->startOfMonth();
        $end = $run->date_to->copy()->endOfMonth();

        while ($cursor->lessThanOrEqualTo($end)) {
            if (! $compute->attempt($company, $cursor->year, $cursor->month)) {
                $this->queueAggregationRetry($run);

                return;
            }

            $cursor->addMonthNoOverflow();
        }
    }

    private function queueAggregationRetry(SriSyncRun $run): void
    {
        try {
            RecomputeSriRunAggregatesJob::forRun($run)->dispatch();
        } catch (Throwable $exception) {
            // El período ya tiene `aggregation_status = failed`; la UI y el
            // comando de barrido permiten reintentar manualmente.
            report($exception);
        }
    }

    /**
     * Importa los XML que llegaron tarde a S3 y quedaron como `available` sin
     * resultado. Evita que un comprobante válido se quede sin procesar solo
     * porque su bloque ya había corrido.
     */
    private function importLateFiles(SriSyncRun $run, ImportSriKeys $keys): void
    {
        $files = $run->files()
            ->where('s3_key', 'like', '%-xml/%')
            ->where('status', SriSyncRunFileStatus::Available)
            ->whereNull('import_outcome')
            ->get();

        if ($files->isEmpty()) {
            return;
        }

        $groups = [];

        foreach ($files as $file) {
            $type = $file->document_type;

            if (! $type instanceof SriDocumentType || $file->s3_key === null) {
                continue;
            }

            $period = $this->periodOfXmlKey($file->s3_key);

            if ($period === null) {
                continue;
            }

            $accessKey = basename((string) $file->file_name, '.xml');

            if ($accessKey === '' || $accessKey === '.xml') {
                continue;
            }

            $groups[$period.'|'.$type->value] ??= [
                'period' => $period,
                'type' => $type,
                'keys' => [],
            ];

            $groups[$period.'|'.$type->value]['keys'][] = $accessKey;
        }

        foreach ($groups as $group) {
            try {
                $keys->handle($run, $group['type'], $group['period'], $group['keys']);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    private function periodOfXmlKey(string $s3Key): ?string
    {
        $pattern = '/\/(\d{4}-(?:0[1-9]|1[0-2]))\/'
            .'[a-z-]+-recibidas-\d{4}-(?:0[1-9]|1[0-2])-xml\/\d{49}\.xml$/';

        return preg_match($pattern, $s3Key, $matches) === 1 ? $matches[1] : null;
    }

    private function aggregateFromFiles(SriSyncRun $run): SriChunkImportResult
    {
        // Solo cuentan los archivos del flujo del run. Un run de emitidos no
        // importa los `*-xml/` de recibidos: contarlos aquí inflaba `found`
        // con comprobantes que el run nunca iba a procesar y el cierre daba
        // `completed` con todo en cero.
        $row = $run->files()
            ->withoutGlobalScopes()
            ->where(function ($query) use ($run): void {
                if ($run->flow === SriSyncFlow::Issued) {
                    $query->where('s3_key', 'like', '%/emitidas-importadas/%');

                    return;
                }

                $query->where('s3_key', 'like', '%-xml/%')
                    ->orWhere('s3_key', 'like', '%/emitidas-importadas/%');
            })
            ->selectRaw('COUNT(*) AS found')
            ->selectRaw("SUM(CASE WHEN import_outcome = 'created' THEN 1 ELSE 0 END) AS imported")
            ->selectRaw("SUM(CASE WHEN import_outcome = 'updated' THEN 1 ELSE 0 END) AS updated")
            ->selectRaw("SUM(CASE WHEN import_outcome = 'skipped' THEN 1 ELSE 0 END) AS skipped")
            ->selectRaw('SUM(CASE WHEN error_code IS NOT NULL THEN 1 ELSE 0 END) AS failed')
            ->selectRaw("SUM(CASE WHEN source = 's3' THEN 1 ELSE 0 END) AS from_s3")
            ->selectRaw("SUM(CASE WHEN source = 'sri' THEN 1 ELSE 0 END) AS from_sri")
            ->first();

        return new SriChunkImportResult(
            found: (int) ($row->found ?? 0),
            imported: (int) ($row->imported ?? 0),
            updated: (int) ($row->updated ?? 0),
            skipped: (int) ($row->skipped ?? 0),
            failed: (int) ($row->failed ?? 0),
            fromS3: (int) ($row->from_s3 ?? 0),
            fromSri: (int) ($row->from_sri ?? 0),
        );
    }
}
