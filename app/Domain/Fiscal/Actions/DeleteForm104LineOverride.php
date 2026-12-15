<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\Form104LineOverride;

/**
 * Retira el valor confirmado de un casillero del 104.
 *
 * El borrador vuelve al cálculo automático. La fila no se destruye: queda con
 * `deleted_at` para conservar quién la había confirmado y con qué motivo.
 */
final readonly class DeleteForm104LineOverride
{
    public function handle(
        Company $company,
        int $year,
        int $month,
        string $lineCode,
        PeriodKind|string $kind = PeriodKind::Monthly,
    ): bool {
        $kind = $kind instanceof PeriodKind ? $kind : PeriodKind::fromValue($kind);
        $month = $kind->startMonth($month);

        $this->assertPeriodEditable($company, $year, $month, $kind);

        $override = Form104LineOverride::query()
            ->where('company_id', $company->id)
            ->where('form_code', Form104Draft::FORM_CODE)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
            ->where('line_code', $lineCode)
            ->first();

        if (! $override instanceof Form104LineOverride) {
            return false;
        }

        $override->delete();

        return true;
    }

    private function assertPeriodEditable(Company $company, int $year, int $month, PeriodKind $kind): void
    {
        $period = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
            ->first();

        if ($period instanceof FiscalPeriod
            && ($period->locked_at !== null || in_array((string) $period->status, ['locked', 'closed'], true))) {
            throw DeclarationLifecycleViolation::periodLocked();
        }
    }
}
