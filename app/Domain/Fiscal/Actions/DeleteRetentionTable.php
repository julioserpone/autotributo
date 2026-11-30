<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Elimina una tabla de retenciones.
 *
 * Permitido siempre que no exista un período fiscal cerrado desde su vigencia.
 * Si la tabla estaba activa, reabre la tabla anterior el día antes.
 */
final readonly class DeleteRetentionTable
{
    public function handle(RetentionRateTable $table): void
    {
        $locked = false;

        if (app(TenantContext::class)->isInitialized()) {
            $locked = FiscalPeriod::query()
                ->whereRaw('(year * 12 + month) >= ?', [$table->effective_from->year * 12 + $table->effective_from->month])
                ->whereNotNull('locked_at')
                ->exists();
        }

        if ($locked) {
            throw new InvalidArgumentException('No se puede eliminar una tabla cuya vigencia toca un período fiscal cerrado.');
        }

        DB::transaction(function () use ($table): void {
            if ($table->status === RetentionTableStatus::Active) {
                $previous = RetentionRateTable::query()
                    ->where('tax_type', $table->tax_type->value)
                    ->where('status', RetentionTableStatus::Superseded->value)
                    ->where('effective_from', '<', $table->effective_from->toDateString())
                    ->orderByDesc('effective_from')
                    ->first();

                if ($previous instanceof RetentionRateTable) {
                    $previous->update(['status' => RetentionTableStatus::Active->value, 'effective_to' => null]);
                }
            }

            $table->delete();
        });
    }
}
