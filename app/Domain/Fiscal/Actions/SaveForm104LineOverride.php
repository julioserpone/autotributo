<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\Form104LineOverride;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Confirma el valor de un casillero del 104 (override del contador).
 *
 * Un override no borra el cálculo: se aplica sobre el borrador y queda en el
 * `payload` de la declaración con su motivo. Se permite mientras el período
 * esté abierto; un período cerrado exige reabrirlo o generar una versión
 * nueva. Volver a guardar el mismo casillero actualiza el valor y conserva una
 * sola fila activa por período.
 */
final readonly class SaveForm104LineOverride
{
    public function handle(
        Company $company,
        User $user,
        int $year,
        int $month,
        string $lineCode,
        int $valueCents,
        string $reason,
        PeriodKind|string $kind = PeriodKind::Monthly,
    ): Form104LineOverride {
        $kind = $kind instanceof PeriodKind ? $kind : PeriodKind::fromValue($kind);
        $month = $kind->startMonth($month);

        $this->assertPeriodEditable($company, $year, $month, $kind);

        return DB::transaction(function () use ($company, $user, $year, $month, $kind, $lineCode, $valueCents, $reason): Form104LineOverride {
            $override = Form104LineOverride::withTrashed()
                ->where('company_id', $company->id)
                ->where('form_code', Form104Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->where('period_kind', $kind->value)
                ->where('line_code', $lineCode)
                ->lockForUpdate()
                ->first();

            if ($override instanceof Form104LineOverride) {
                if ($override->trashed()) {
                    $override->restore();
                }

                $override->fill([
                    'value_cents' => $valueCents,
                    'reason' => $reason,
                    'updated_by' => $user->id,
                ])->save();

                return $override->refresh();
            }

            return Form104LineOverride::query()->create([
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'form_code' => Form104Draft::FORM_CODE,
                'year' => $year,
                'month' => $month,
                'period_kind' => $kind->value,
                'line_code' => $lineCode,
                'value_cents' => $valueCents,
                'reason' => $reason,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
        });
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
