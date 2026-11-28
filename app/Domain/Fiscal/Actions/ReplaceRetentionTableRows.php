<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reemplaza las filas de una tabla existente con un conjunto nuevo.
 *
 * Si la tabla estaba activa, la devuelve a `draft` y reabre la tabla anterior
 * (su `effective_to` vuelve a `null`). La contadora debe activarla de nuevo
 * tras revisar el diff. No se permite si hay un período fiscal cerrado desde
 * la vigencia de la tabla.
 */
final readonly class ReplaceRetentionTableRows
{
    public function __construct(private ValidateRetentionRows $validate) {}

    /**
     * @param  list<RetentionTableRow>  $rows
     */
    public function handle(
        RetentionRateTable $table,
        array $rows,
        ?string $sourceFileName = null,
        ?string $sourceChecksum = null,
        ?User $user = null,
    ): RetentionRateTable {
        $issues = $this->validate->handle($rows);

        if ($issues !== []) {
            throw new InvalidArgumentException(implode(' ', $issues));
        }

        $this->assertNoLockedPeriods($table->effective_from);

        return DB::transaction(function () use ($table, $rows, $sourceFileName, $sourceChecksum, $user): RetentionRateTable {
            $wasActive = $table->status === RetentionTableStatus::Active;

            if ($wasActive) {
                $this->reopenPreviousTable($table);
            }

            $table->rates()->delete();

            foreach ($rows as $index => $row) {
                $rate = RetentionRate::query()->create([
                    'retention_rate_table_id' => $table->id,
                    'tax_type' => $table->tax_type->value,
                    'code' => $row->code,
                    'form_103_field' => $row->form103Field,
                    'rate' => $row->rate,
                    'rate_kind' => $row->kind->value,
                    'rate_expression' => $row->rateExpression,
                    'changed_in_publication' => $row->changedInPublication,
                    'label' => $row->label,
                    'applies_to' => null,
                    'valid_from' => $table->effective_from->toDateString(),
                    'valid_to' => $table->effective_to?->toDateString(),
                    'legal_basis' => $row->legalBasis,
                    'source' => $sourceFileName ?? $table->source_file_name ?? 'import',
                    'published_at' => $table->published_at?->toDateString(),
                    'checksum' => null,
                ]);

                foreach ($row->options as $optionIndex => $option) {
                    $rate->options()->create([
                        'rate' => $option['rate'] ?? null,
                        'condition_key' => $option['condition_key'] ?? null,
                        'condition_label' => $option['condition_label'] ?? null,
                        'legal_basis' => $option['legal_basis'] ?? null,
                        'display_order' => $optionIndex,
                    ]);
                }
            }

            $table->fill([
                'status' => RetentionTableStatus::Draft->value,
                'revision' => $table->revision + 1,
                'source_file_name' => $sourceFileName ?? $table->source_file_name,
                'source_checksum' => $sourceChecksum ?? $table->source_checksum,
                'row_count' => count($rows),
                'imported_by' => $user?->id,
                'imported_at' => now(),
                'activated_by' => null,
                'activated_at' => null,
            ]);
            $table->save();

            $table->refresh();

            return $table;
        });
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertNoLockedPeriods(Carbon $from): void
    {
        $locked = false;

        if (app(TenantContext::class)->isInitialized()) {
            $locked = FiscalPeriod::query()
                ->whereRaw('(year * 12 + month) >= ?', [$from->year * 12 + $from->month])
                ->whereNotNull('locked_at')
                ->exists();
        }

        if ($locked) {
            throw new InvalidArgumentException('No se puede modificar una tabla cuya vigencia toca un período fiscal cerrado.');
        }
    }

    private function reopenPreviousTable(RetentionRateTable $table): void
    {
        $previous = RetentionRateTable::query()
            ->where('tax_type', $table->tax_type->value)
            ->where('effective_from', '<', $table->effective_from->toDateString())
            ->where('status', RetentionTableStatus::Superseded->value)
            ->orderByDesc('effective_from')
            ->first();

        if ($previous instanceof RetentionRateTable) {
            $previous->update(['effective_to' => null]);
        }
    }
}
