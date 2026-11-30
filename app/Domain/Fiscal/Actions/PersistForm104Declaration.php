<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Exceptions\FiscalDeclarationNotReady;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Genera y persiste el borrador del Formulario 104 (F5-02).
 *
 * Reutiliza `BuildForm104Draft` para no duplicar el cálculo de los casilleros.
 * Un borrador existente se regenera en el mismo registro; si la última
 * generación ya estaba cerrada, se crea una versión nueva enlazada a la
 * anterior. No cierra el período ni cambia su estado: eso es F5-05.
 */
final readonly class PersistForm104Declaration
{
    public function __construct(private BuildForm104Draft $build) {}

    public function handle(Company $company, User $user, int $year, int $month): TaxDeclaration
    {
        $draft = $this->build->handle($company, $year, $month);

        $this->assertReady($draft);

        $payload = $draft->toArray();

        return DB::transaction(function () use ($company, $user, $year, $month, $payload): TaxDeclaration {
            $existingDraft = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form104Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->where('status', TaxDeclaration::STATUS_DRAFT)
                ->lockForUpdate()
                ->first();

            if ($existingDraft instanceof TaxDeclaration) {
                $existingDraft->forceFill([
                    'payload' => $payload,
                    'created_by' => $user->id,
                ])->save();

                return $existingDraft->refresh();
            }

            $latest = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form104Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->orderByDesc('version')
                ->first();

            $version = $latest instanceof TaxDeclaration ? (int) $latest->version + 1 : 1;

            return TaxDeclaration::query()->create([
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'form_code' => Form104Draft::FORM_CODE,
                'year' => $year,
                'month' => $month,
                'version' => $version,
                'status' => TaxDeclaration::STATUS_DRAFT,
                'payload' => $payload,
                'previous_declaration_id' => $latest?->id,
                'created_by' => $user->id,
            ]);
        });
    }

    private function assertReady(Form104Draft $draft): void
    {
        if (! $draft->period['has_period']) {
            throw FiscalDeclarationNotReady::withoutPeriod();
        }

        if ($draft->period['aggregation_status'] !== FiscalPeriod::AGGREGATION_COMPLETED) {
            throw FiscalDeclarationNotReady::aggregationFailed($draft->period['aggregation_error']);
        }
    }
}
