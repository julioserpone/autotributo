<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Sri\Data\SriChunkImportResult;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Models\SriSyncRun;

/**
 * Agrega el resultado de un run desde las filas persistidas en
 * `sri_sync_run_files`.
 *
 * Es la fuente de verdad tanto para el avance en caliente durante la
 * importación como para el cierre del run: un bloque reintentado no duplica
 * conteos y un worker caído no deja el cierre dependiendo de su memoria.
 */
final readonly class AggregateSriRunFiles
{
    public function handle(SriSyncRun $run): SriChunkImportResult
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
            ->selectRaw("SUM(CASE WHEN source = 'sri' THEN 1 ELSE 0 END) AS from_sri")
            ->selectRaw("SUM(CASE WHEN source IN ('s3', 'ride') THEN 1 ELSE 0 END) AS from_s3")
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
