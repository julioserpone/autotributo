<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\IvaQuestion;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\IvaDeclarationProfile;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Guarda y confirma el cuestionario del paso 2 del 104 (F5-09b).
 *
 * Las respuestas derivadas se recalculan y se persisten con el perfil: así la
 * declaración conserva la foto del perfil con el que se generó. Las preguntas
 * determinadas automáticamente (1.1 comercio exterior/activos fijos, 1.2 notas
 * de crédito, 1.3 turismo y 1.6 retenciones) parten de la evidencia del período
 * pero aceptan la corrección del usuario; 1.7 (materiales de construcción) y
 * 1.8 (sustitutiva) nacen en «No» y el usuario puede cambiarlas. Si ya existe
 * una declaración aprobada o presentada para el período, el perfil queda
 * bloqueado y el cambio exige una versión nueva.
 */
final readonly class SaveIvaDeclarationProfile
{
    public function __construct(private ResolveIvaDeclarationProfile $resolve) {}

    /**
     * @param  array<string, mixed>  $answers
     */
    public function handle(
        Company $company,
        User $user,
        int $year,
        int $month,
        PeriodKind $kind,
        array $answers,
    ): IvaDeclarationProfile {
        $startMonth = $kind->startMonth($month);

        $this->assertNotLocked($company, $year, $startMonth, $kind);

        $resolved = $this->resolve->handle($company, $year, $startMonth, $kind);

        $normalized = [];

        foreach (IvaQuestion::ordered() as $question) {
            $value = $answers[$question->value] ?? null;

            // Las derivadas no se confían al cliente: se recalculan.
            if ($question->isDerived()) {
                $value = $resolved['answers'][$question->value] ?? false;
            }

            // Una pregunta con sugerencia conserva la sugerencia si el cliente
            // no envía un valor explícito (la UI normalmente envía todos).
            if ($question->isSuggested() && ! is_bool($value)) {
                $value = $resolved['answers'][$question->value] ?? $question->defaultAnswer();
            }

            if ($question->isMandatory() && ! is_bool($value)) {
                throw new InvalidArgumentException(
                    'Hay una pregunta obligatoria sin respuesta antes de guardar el perfil.',
                );
            }

            $normalized[$question->value] = is_bool($value)
                ? $value
                : (bool) $question->defaultAnswer();
        }

        return DB::transaction(function () use ($company, $user, $year, $startMonth, $kind, $normalized): IvaDeclarationProfile {
            $profile = IvaDeclarationProfile::query()
                ->where('company_id', $company->id)
                ->where('year', $year)
                ->where('month', $startMonth)
                ->where('period_kind', $kind->value)
                ->lockForUpdate()
                ->first();

            $attributes = [
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'year' => $year,
                'month' => $startMonth,
                'period_kind' => $kind->value,
                'answers' => $normalized,
                'source' => IvaDeclarationProfile::SOURCE_CONFIRMED,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
            ];

            if ($profile instanceof IvaDeclarationProfile) {
                $profile->forceFill($attributes)->save();

                return $profile->refresh();
            }

            return IvaDeclarationProfile::query()->create($attributes);
        });
    }

    private function assertNotLocked(Company $company, int $year, int $month, PeriodKind $kind): void
    {
        $locked = TaxDeclaration::query()
            ->where('company_id', $company->id)
            ->where('form_code', '104')
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
            ->whereIn('status', DeclarationStatus::lockedValues())
            ->exists();

        if ($locked) {
            throw DeclarationLifecycleViolation::profileLocked();
        }
    }
}
