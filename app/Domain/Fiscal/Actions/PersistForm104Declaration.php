<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Exceptions\FiscalDeclarationNotReady;
use App\Domain\Fiscal\Models\DeclarationLineEntry;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Support\DeclarationChecksum;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Genera y persiste el borrador del Formulario 104 (F5-02/F5-05).
 *
 * Reutiliza `BuildForm104Draft` para no duplicar el cálculo de los casilleros.
 * Mientras la última versión siga en borrador se regenera en el mismo
 * registro; si ya está en revisión, aprobada o presentada se crea la versión
 * siguiente, que exige motivo y deja la anterior en `superseded`.
 *
 * No cierra el período ni lo presenta ante el SRI: el ciclo de vida de la
 * declaración vive en `TransitionDeclaration`.
 */
final readonly class PersistForm104Declaration
{
    public function __construct(private BuildForm104Draft $build) {}

    public function handle(
        Company $company,
        User $user,
        int $year,
        int $month,
        ?string $reason = null,
        PeriodKind|string $kind = PeriodKind::Monthly,
    ): TaxDeclaration {
        $kind = $kind instanceof PeriodKind ? $kind : PeriodKind::fromValue($kind);
        $month = $kind->startMonth($month);

        $draft = $this->build->handle($company, $year, $month, $kind);

        $this->assertReady($draft);

        $payload = $draft->toArray();
        $checksum = DeclarationChecksum::of($payload);

        return DB::transaction(function () use ($company, $user, $year, $month, $kind, $draft, $payload, $checksum, $reason): TaxDeclaration {
            $existingDraft = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form104Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->where('period_kind', $kind->value)
                ->where('status', DeclarationStatus::Draft->value)
                ->lockForUpdate()
                ->first();

            if ($existingDraft instanceof TaxDeclaration) {
                $existingDraft->forceFill([
                    'payload' => $payload,
                    'checksum' => $checksum,
                    'created_by' => $user->id,
                ])->save();

                $this->syncLineEntries($existingDraft, $draft);

                return $existingDraft->refresh();
            }

            $latest = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form104Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->where('period_kind', $kind->value)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            $reason = $this->normalizeReason($reason);

            if ($latest instanceof TaxDeclaration && $reason === null) {
                throw DeclarationLifecycleViolation::reasonRequired();
            }

            $version = $latest instanceof TaxDeclaration ? (int) $latest->version + 1 : 1;

            $declaration = TaxDeclaration::query()->create([
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'form_code' => Form104Draft::FORM_CODE,
                'year' => $year,
                'month' => $month,
                'period_kind' => $kind->value,
                'version' => $version,
                'status' => DeclarationStatus::Draft,
                'payload' => $payload,
                'checksum' => $checksum,
                'supersedes_id' => $latest?->id,
                'created_by' => $user->id,
            ]);

            $this->recordEvent($declaration, null, DeclarationStatus::Draft, $user, $reason);

            $this->syncLineEntries($declaration, $draft);

            if ($latest instanceof TaxDeclaration && $latest->status->isLocked()) {
                $previousStatus = $latest->status;

                $latest->forceFill(['status' => DeclarationStatus::Superseded])->save();

                $this->recordEvent($latest, $previousStatus, DeclarationStatus::Superseded, $user, $reason);
            }

            return $declaration->refresh();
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

    private function normalizeReason(?string $reason): ?string
    {
        $trimmed = $reason === null ? '' : trim($reason);

        return $trimmed === '' ? null : $trimmed;
    }

    private function syncLineEntries(TaxDeclaration $declaration, Form104Draft $draft): void
    {
        DeclarationLineEntry::query()
            ->where('tax_declaration_id', $declaration->id)
            ->delete();

        $period = FiscalPeriod::query()
            ->where('company_id', $declaration->company_id)
            ->where('year', $declaration->year)
            ->where('month', $declaration->month)
            ->where('period_kind', $declaration->period_kind->value)
            ->first();

        foreach ($draft->toArray()['lines'] ?? [] as $line) {
            if (! is_array($line)) {
                continue;
            }

            $value = $line['value_cents'] ?? null;
            $overridden = ($line['overridden'] ?? false) === true;
            $override = is_array($line['override'] ?? null) ? $line['override'] : null;

            if (! is_int($value)) {
                continue;
            }

            // Un cero calculado no aporta trazabilidad; un cero confirmado por
            // el contador sí es una decisión y debe quedar registrado.
            if ($value === 0 && ! $overridden) {
                continue;
            }

            DeclarationLineEntry::query()->create([
                'tenant_id' => $declaration->tenant_id,
                'tax_declaration_id' => $declaration->id,
                'line_code' => (string) ($line['field'] ?? $line['line_code'] ?? ''),
                'source_type' => $overridden ? 'manual_override' : 'period_aggregates',
                'source_id' => $overridden
                    ? (is_int($override['id'] ?? null) ? $override['id'] : null)
                    : $period?->id,
                'amount_cents' => $value,
            ]);
        }
    }

    private function recordEvent(
        TaxDeclaration $declaration,
        ?DeclarationStatus $from,
        DeclarationStatus $to,
        User $user,
        ?string $reason,
    ): void {
        DeclarationStatusEvent::query()->create([
            'tenant_id' => $declaration->tenant_id,
            'tax_declaration_id' => $declaration->id,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'user_id' => $user->id,
        ]);
    }
}
