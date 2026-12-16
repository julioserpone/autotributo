<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use Illuminate\Support\Facades\DB;

/**
 * Actualiza `totals` del run con lo procesado hasta el momento.
 *
 * Se invoca al terminar cada bloque de importación para que la UI reciba un
 * avance progresivo (el modelo emite `SriSyncProgressUpdated` al guardarse) en
 * lugar de quedarse en el porcentaje inicial hasta el cierre.
 */
final readonly class RefreshSriRunProgress
{
    public function __construct(private AggregateSriRunFiles $aggregate) {}

    public function handle(SriSyncRun $run): SriSyncRun
    {
        // Dos bloques pueden terminar a la vez: el bloqueo de la fila evita
        // que un cálculo anterior sobrescriba un avance más nuevo.
        return DB::transaction(function () use ($run): SriSyncRun {
            $locked = SriSyncRun::query()
                ->withoutGlobalScopes()
                ->where('tenant_id', $run->tenant_id)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof SriSyncRun) {
                return $run;
            }

            if ($locked->status !== SriSyncRunStatus::Parsing) {
                return $locked;
            }

            $result = $this->aggregate->handle($locked);
            $totals = $locked->totals ?? [];

            $totals['found'] = max((int) ($totals['found'] ?? 0), $result->found);
            $totals['imported'] = $result->imported;
            $totals['updated'] = $result->updated;
            $totals['skipped'] = $result->skipped;
            $totals['failed'] = $result->failed;
            $totals['from_s3'] = $result->fromS3;
            $totals['from_sri'] = $result->fromSri;

            $locked->totals = $totals;
            $locked->save();

            return $locked;
        });
    }
}
