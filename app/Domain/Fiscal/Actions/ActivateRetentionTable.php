<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Activa manualmente una tabla de retenciones.
 *
 * Cierra la tabla anterior el día antes y la deja en `superseded`. No hay
 * activación automática: la contadora debe hacerlo de forma explícita.
 */
final readonly class ActivateRetentionTable
{
    public function handle(RetentionRateTable $table, ?User $user = null): RetentionRateTable
    {
        if ($table->status !== RetentionTableStatus::Draft) {
            throw new InvalidArgumentException('Solo se puede activar una tabla en borrador.');
        }

        if ($table->effective_from->day !== 1) {
            throw new InvalidArgumentException('La vigencia debe empezar el día 1 del mes.');
        }

        $this->assertNoLockedPeriods($table->effective_from);

        $previous = RetentionRateTable::query()
            ->where('tax_type', $table->tax_type->value)
            ->where('status', RetentionTableStatus::Active->value)
            ->where('effective_from', '<', $table->effective_from->toDateString())
            ->orderByDesc('effective_from')
            ->first();

        if ($previous instanceof RetentionRateTable
            && $previous->effective_from->gt($table->effective_from)) {
            throw new InvalidArgumentException('No se puede activar una tabla anterior a la activa.');
        }

        if (RetentionRateTable::query()
            ->where('tax_type', $table->tax_type->value)
            ->where('status', RetentionTableStatus::Active->value)
            ->where('effective_from', '=', $table->effective_from->toDateString())
            ->exists()) {
            throw new InvalidArgumentException('Ya existe una tabla activa para ese período.');
        }

        return DB::transaction(function () use ($table, $user, $previous): RetentionRateTable {
            if ($previous instanceof RetentionRateTable) {
                $previous->update([
                    'status' => RetentionTableStatus::Superseded->value,
                    'effective_to' => $table->effective_from->copy()->subDay()->toDateString(),
                ]);
            }

            $table->update([
                'status' => RetentionTableStatus::Active->value,
                'effective_to' => null,
                'activated_by' => $user?->id,
                'activated_at' => now(),
            ]);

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
            throw new InvalidArgumentException('No se puede activar una tabla cuya vigencia toca un período fiscal cerrado.');
        }
    }
}
