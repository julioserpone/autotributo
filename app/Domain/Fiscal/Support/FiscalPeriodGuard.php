<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Support;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\FiscalPeriod;
use Illuminate\Support\Carbon;

/**
 * Impide capturas fiscales sobre comprobantes de un período cerrado.
 *
 * Un período está cerrado cuando tiene `locked_at` o su estado es `locked` /
 * `closed`. Se evalúa el rango real del período (mensual, semestral o anual),
 * no solo el año/mes del comprobante.
 */
final readonly class FiscalPeriodGuard
{
    public function assertEditable(Company $company, Carbon|string $date): void
    {
        if (! $this->isEditable($company, $date)) {
            throw DeclarationLifecycleViolation::periodLocked();
        }
    }

    /**
     * Indica si la fecha cae fuera de todo período cerrado de la empresa.
     *
     * Las reglas de naturaleza IVA solo se aplican a comprobantes editables;
     * así una regla nueva no modifica un período ya cerrado.
     */
    public function isEditable(Company $company, Carbon|string $date): bool
    {
        $day = $date instanceof Carbon ? $date->copy()->startOfDay() : Carbon::parse($date)->startOfDay();

        $periods = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $day->year)
            ->where(function ($query): void {
                $query->whereNotNull('locked_at')
                    ->orWhereIn('status', ['locked', 'closed']);
            })
            ->get();

        foreach ($periods as $period) {
            if ($day->betweenIncluded($period->startsAt(), $period->endsAt())) {
                return false;
            }
        }

        return true;
    }
}
