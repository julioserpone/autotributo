<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Mueve una declaración a lo largo de su ciclo de vida (F5-05).
 *
 * `draft → in_review → approved → filed`, con vuelta a `draft` cuando la
 * revisión pide cambios. Cada transición queda en el historial; aprobar y
 * presentar congelan el contenido y presentar exige la referencia del SRI.
 */
final readonly class TransitionDeclaration
{
    public function __construct(private ReconcileDeclaration $reconcile) {}

    public function handle(
        Company $company,
        TaxDeclaration $declaration,
        User $user,
        DeclarationStatus $target,
        ?string $reason = null,
        ?string $filedReference = null,
    ): TaxDeclaration {
        return DB::transaction(function () use ($company, $declaration, $user, $target, $reason, $filedReference): TaxDeclaration {
            $locked = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->whereKey($declaration->id)
                ->lockForUpdate()
                ->firstOrFail();

            $from = $locked->status;

            if (! $from->canTransitionTo($target)) {
                throw DeclarationLifecycleViolation::invalidTransition($from, $target);
            }

            $reason = $this->normalizeText($reason);
            $reference = $this->normalizeText($filedReference);

            if ($target === DeclarationStatus::Draft && $reason === null) {
                throw DeclarationLifecycleViolation::reasonRequired();
            }

            if ($target === DeclarationStatus::Filed && $reference === null) {
                throw DeclarationLifecycleViolation::referenceRequired();
            }

            if ($target === DeclarationStatus::Approved && $locked->form_code === '104') {
                $this->assertSatisfiesValidation($locked);

                $differences = $this->reconcile->handle($locked);

                if ($differences !== [] && $reason === null) {
                    throw DeclarationLifecycleViolation::unjustifiedDifferences(count($differences));
                }
            }

            $attributes = ['status' => $target];

            if ($target === DeclarationStatus::Approved) {
                $attributes['approved_by'] = $user->id;
                $attributes['approved_at'] = now();
                $attributes['locked_at'] = now();
            }

            if ($target === DeclarationStatus::Filed) {
                $attributes['filed_at'] = now();
                $attributes['filed_reference'] = $reference;
            }

            $locked->forceFill($attributes)->save();

            DeclarationStatusEvent::query()->create([
                'tenant_id' => $locked->tenant_id,
                'tax_declaration_id' => $locked->id,
                'from_status' => $from,
                'to_status' => $target,
                'reason' => $reason,
                'user_id' => $user->id,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Validaciones del SRI (F5-09f): no se aprueba una declaración que
     * incumpla `605 ≤ 615`, `606 ≤ 617`, `608 ≤ 619`, `802 ≤ 731` y `≤ 522`,
     * `700 > 0 ⇒ 702 > 0`, `601`/`602` mutuamente excluyentes o
     * `890 > 0 ⇒ 104`.
     */
    private function assertSatisfiesValidation(TaxDeclaration $declaration): void
    {
        $payload = is_array($declaration->payload) ? $declaration->payload : [];
        $findings = is_array($payload['validation_findings'] ?? null) ? $payload['validation_findings'] : [];
        $messages = [];

        foreach ($findings as $finding) {
            if (is_array($finding) && ($finding['severity'] ?? 'error') === 'error' && is_string($finding['message'] ?? null)) {
                $messages[] = $finding['message'];
            }
        }

        if ($messages !== []) {
            throw DeclarationLifecycleViolation::validationFindings($messages);
        }
    }

    private function normalizeText(?string $value): ?string
    {
        $trimmed = $value === null ? '' : trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
