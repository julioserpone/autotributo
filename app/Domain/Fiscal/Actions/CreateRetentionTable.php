<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateOption;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Crea una tabla de retenciones con sus conceptos y opciones.
 *
 * No decide si se activa: eso es `ActivateRetentionTable`. Aquí solo se persiste
 * en `draft` (o en el estado que se pida, útil para la precarga).
 */
final readonly class CreateRetentionTable
{
    public function __construct(private ValidateRetentionRows $validate) {}

    /**
     * @param  list<RetentionTableRow>  $rows
     */
    public function handle(
        RetentionTaxType $taxType,
        CarbonImmutable $effectiveFrom,
        string $name,
        array $rows,
        ?string $sourceFileName = null,
        ?string $sourceChecksum = null,
        ?User $user = null,
        ?string $notes = null,
        RetentionTableStatus $status = RetentionTableStatus::Draft,
        int $rowCount = 0,
    ): RetentionRateTable {
        if ($effectiveFrom->day !== 1) {
            throw new InvalidArgumentException('La vigencia debe empezar el día 1 del mes.');
        }

        $issues = $this->validate->handle($rows);

        if ($issues !== []) {
            throw new InvalidArgumentException(implode(' ', $issues));
        }

        if (RetentionRateTable::query()
            ->where('tax_type', $taxType->value)
            ->where('effective_from', $effectiveFrom->toDateString())
            ->exists()) {
            throw new InvalidArgumentException('Ya existe una tabla de retenciones para ese mes, año y tipo de impuesto.');
        }

        return DB::transaction(function () use (
            $taxType, $effectiveFrom, $name, $rows, $sourceFileName, $sourceChecksum,
            $user, $notes, $status, $rowCount,
        ): RetentionRateTable {
            $table = RetentionRateTable::query()->create([
                'tax_type' => $taxType->value,
                'name' => $name,
                'effective_from' => $effectiveFrom->toDateString(),
                'status' => $status->value,
                'revision' => 1,
                'published_at' => null,
                'source_file_name' => $sourceFileName,
                'source_checksum' => $sourceChecksum,
                'row_count' => $rowCount ?: count($rows),
                'imported_by' => $user?->id,
                'imported_at' => now(),
                'notes' => $notes,
            ]);

            foreach ($rows as $index => $row) {
                $rate = RetentionRate::query()->create([
                    'retention_rate_table_id' => $table->id,
                    'tax_type' => $taxType->value,
                    'code' => $row->code,
                    'form_103_field' => $row->form103Field,
                    'rate' => $row->rate,
                    'rate_kind' => $row->kind->value,
                    'rate_expression' => $row->rateExpression,
                    'changed_in_publication' => $row->changedInPublication,
                    'label' => $row->label,
                    'applies_to' => null,
                    'valid_from' => $effectiveFrom->toDateString(),
                    'valid_to' => null,
                    'legal_basis' => $row->legalBasis,
                    'source' => $sourceFileName ?? 'import',
                    'published_at' => null,
                    'checksum' => null,
                ]);

                foreach ($row->options as $optionIndex => $option) {
                    RetentionRateOption::query()->create([
                        'retention_rate_id' => $rate->id,
                        'rate' => $option['rate'] ?? null,
                        'condition_key' => $option['condition_key'] ?? null,
                        'condition_label' => $option['condition_label'] ?? null,
                        'legal_basis' => $option['legal_basis'] ?? null,
                        'display_order' => $optionIndex,
                    ]);
                }
            }

            return $table;
        });
    }
}
