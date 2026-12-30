<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Support\DeclarationChecksum;
use App\Models\User;

/**
 * Datos sintéticos para las pruebas de exportación (F5-08).
 *
 * Ninguna cifra, RUC ni nombre proviene de un contribuyente real.
 */
final class DeclarationExportFixtures
{
    public const RUC = '1790016919001';

    public const LEGAL_NAME = 'ACME EXPORTACIONES S.A.';

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public static function form104Payload(?array $lines = null): array
    {
        return [
            'company' => [
                'public_id' => 'company-export-fixture',
                'legal_name' => self::LEGAL_NAME,
                'ruc' => self::RUC,
            ],
            'period' => [
                'form_code' => '104',
                'resolution' => 'NAC-DGERCGC16-00000210',
                'year' => 2026,
                'month' => 9,
                'period_kind' => 'monthly',
                'period_label' => 'Septiembre 2026',
                'from' => '2026-09-01',
                'to' => '2026-09-30',
                'has_period' => true,
                'aggregation_status' => 'completed',
                'aggregation_error' => null,
            ],
            'status' => [
                'draft' => false,
                'editable' => false,
                'source' => 'declaration',
                'requires_signoff' => false,
                'notice' => '',
            ],
            'lines' => $lines ?? self::form104Lines(),
            'proportionality' => ['factor' => '1.000000'],
            'previous_periods' => [],
            'findings' => [],
            'profile' => [],
            'carry_forward' => [],
            'iva_nature' => ['complete' => true],
            'validation_findings' => [],
            'official_form' => [
                'sections' => [
                    ['key' => 'sales', 'title' => 'VENTAS'],
                    ['key' => 'purchases', 'title' => 'ADQUISICIONES'],
                    ['key' => 'summary', 'title' => 'RESUMEN'],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function form104Lines(): array
    {
        return [
            self::line('401', 'sales', 'Ventas locales tarifa 15 %', 500_000),
            self::line('411', 'sales', 'Ventas locales tarifa 15 % (netas)', 500_000),
            self::line('421', 'sales', 'IVA generado tarifa 15 %', 75_000),
            self::line('500', 'purchases', 'Adquisiciones locales con crédito', 200_000),
            self::line('520', 'purchases', 'Base imponible tarifa 15 %', 200_000),
            self::line('564', 'purchases', 'IVA acreditado proporcional', 30_000, [
                'overridden' => true,
                'override_reason' => 'Confirmado contra hoja de trabajo',
                'note' => 'Confirmado por el contador',
            ]),
            self::line('601', 'summary', 'IVA causado', 75_000),
            self::line('602', 'summary', 'Crédito tributario aplicable', 30_000),
            self::line('615', 'summary', 'Subtotal impuesto a pagar', 45_000),
            self::line('902', 'summary', 'Total a pagar', 45_000),
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function line(string $field, string $section, string $label, int $valueCents, array $overrides = []): array
    {
        return [
            'field' => $field,
            'line_code' => $field,
            'section' => $section,
            'label' => $label,
            'data_type' => 'amount',
            'value_cents' => $valueCents,
            'rate' => null,
            'unavailable' => false,
            'incomplete' => false,
            'manual' => false,
            'overridden' => false,
            'requires_signoff' => false,
            'visible' => true,
            'note' => null,
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $attributes
     */
    public static function declaration(
        Company $company,
        User $user,
        ?array $payload = null,
        array $attributes = [],
    ): TaxDeclaration {
        $payload ??= self::form104Payload();

        return TaxDeclaration::query()->create([
            'tenant_id' => $company->tenant_id,
            'company_id' => $company->id,
            'form_code' => '104',
            'year' => 2026,
            'month' => 9,
            'period_kind' => PeriodKind::Monthly,
            'version' => 1,
            'status' => DeclarationStatus::Approved,
            'payload' => $payload,
            'checksum' => DeclarationChecksum::of($payload),
            'approved_by' => $user->id,
            'approved_at' => now(),
            ...$attributes,
        ]);
    }
}
