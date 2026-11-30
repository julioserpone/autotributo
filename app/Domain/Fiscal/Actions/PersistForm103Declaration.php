<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form103Draft;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Support\DeclarationChecksum;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final readonly class PersistForm103Declaration
{
    public function __construct(private BuildForm103Draft $build) {}

    public function handle(Company $company, User $user, int $year, int $month, ?string $reason = null): TaxDeclaration
    {
        $draft = $this->build->handle($company, $year, $month);

        $this->assertReady($draft);

        $payload = $draft->toArray();
        $checksum = DeclarationChecksum::of($payload);

        return DB::transaction(function () use ($company, $user, $year, $month, $payload, $checksum, $reason): TaxDeclaration {
            $existingDraft = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form103Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->where('status', DeclarationStatus::Draft->value)
                ->lockForUpdate()
                ->first();

            if ($existingDraft instanceof TaxDeclaration) {
                $existingDraft->forceFill([
                    'payload' => $payload,
                    'checksum' => $checksum,
                    'created_by' => $user->id,
                ])->save();

                return $existingDraft->refresh();
            }

            $latest = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form103Draft::FORM_CODE)
                ->where('year', $year)
                ->where('month', $month)
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            $reason = $this->normalizeReason($reason);

            if ($latest instanceof TaxDeclaration && $reason === null && $latest->status !== DeclarationStatus::Draft) {
                throw DeclarationLifecycleViolation::reasonRequired();
            }

            $version = $latest instanceof TaxDeclaration ? (int) $latest->version + 1 : 1;

            $declaration = TaxDeclaration::query()->create([
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'form_code' => Form103Draft::FORM_CODE,
                'year' => $year,
                'month' => $month,
                'version' => $version,
                'status' => DeclarationStatus::Draft,
                'payload' => $payload,
                'checksum' => $checksum,
                'supersedes_id' => $latest instanceof TaxDeclaration && $latest->status !== DeclarationStatus::Draft ? $latest->id : null,
                'created_by' => $user->id,
            ]);

            DeclarationStatusEvent::query()->create([
                'tenant_id' => $declaration->tenant_id,
                'tax_declaration_id' => $declaration->id,
                'from_status' => null,
                'to_status' => DeclarationStatus::Draft,
                'reason' => $reason,
                'user_id' => $user->id,
            ]);

            if ($latest instanceof TaxDeclaration && $latest->status->isLocked()) {
                $previousStatus = $latest->status;

                $latest->forceFill(['status' => DeclarationStatus::Superseded])->save();

                DeclarationStatusEvent::query()->create([
                    'tenant_id' => $latest->tenant_id,
                    'tax_declaration_id' => $latest->id,
                    'from_status' => $previousStatus,
                    'to_status' => DeclarationStatus::Superseded,
                    'reason' => $reason,
                    'user_id' => $user->id,
                ]);
            }

            return $declaration->refresh();
        });
    }

    private function assertReady(Form103Draft $draft): void
    {
        // El Formulario 103 se deriva de los comprobantes de retención; no
        // depende de la agregación del período.
    }

    private function normalizeReason(?string $reason): ?string
    {
        $trimmed = $reason === null ? '' : trim($reason);

        return $trimmed === '' ? null : $trimmed;
    }
}
