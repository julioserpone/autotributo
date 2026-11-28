<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use Carbon\CarbonInterface;

/**
 * Resuelve el concepto de retención vigente en una fecha de documento.
 *
 * La vigencia se evalúa contra la **fecha de emisión del comprobante**, nunca
 * contra `now()`. Si no hay tabla activa que cubra la fecha, devuelve `null`.
 */
final readonly class ResolveRetentionRate
{
    public function forDocument(
        CarbonInterface $documentDate,
        RetentionTaxType $taxType,
        string $atsCode,
    ): ?RetentionRate {
        $table = RetentionRateTable::query()
            ->forDate($documentDate->toDateString())
            ->where('tax_type', $taxType->value)
            ->first();

        if (! $table instanceof RetentionRateTable) {
            return null;
        }

        return RetentionRate::query()
            ->where('retention_rate_table_id', $table->id)
            ->where('code', $atsCode)
            ->first();
    }

    /**
     * @return list<RetentionRateTable>
     */
    public function tablesForDate(CarbonInterface $documentDate, ?RetentionTaxType $taxType = null): array
    {
        $query = RetentionRateTable::query()->forDate($documentDate->toDateString());

        if ($taxType instanceof RetentionTaxType) {
            $query->where('tax_type', $taxType->value);
        }

        return array_values($query->get()->all());
    }
}
