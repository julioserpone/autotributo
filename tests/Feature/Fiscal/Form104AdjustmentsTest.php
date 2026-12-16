<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\BuildForm104Draft;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentRelation;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @param  list<array<string, mixed>>  $lines
 * @return array<string, mixed>
 */
function adjustmentLine(array $lines, string $field): array
{
    foreach ($lines as $line) {
        if ($line['field'] === $field) {
            return $line;
        }
    }

    throw new RuntimeException("Campo {$field} no presente en el borrador.");
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919001',
    ]);

    app(SyncFiscalCatalogs::class)->handle();

    $this->period = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 9,
        'status' => 'open',
        'opened_at' => now(),
    ]);

    // Venta gravada al 15 %: 1.000,00 de base y 150,00 de IVA.
    PeriodAggregate::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'fiscal_period_id' => $this->period->id,
        'direction' => 'sales',
        'document_type' => SriDocumentType::FiscalDocument->value,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 100_000,
        'tax_cents' => 15_000,
        'retention_cents' => 0,
        'documents_count' => 1,
        'computed_at' => now(),
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * Crea una nota de crédito del período con su impuesto y, opcionalmente, la
 * relación con la factura que corrige.
 */
function creditNote(object $test, bool $related, int $baseCents = 20_000, int $taxCents = 3_000): FiscalDocument
{
    $note = FiscalDocument::factory()->create([
        'tenant_id' => $test->tenant->id,
        'company_id' => $test->company->id,
        'document_type' => SriDocumentType::CreditNote,
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'issuer_ruc' => $test->company->ruc,
        'issue_date' => '2026-09-15',
        'subtotal_cents' => $baseCents,
        'tax_cents' => $taxCents,
        'total_cents' => $baseCents + $taxCents,
    ]);

    $note->taxes()->create([
        'tenant_id' => $test->tenant->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => '15.000000',
        'base_cents' => $baseCents,
        'amount_cents' => $taxCents,
    ]);

    if ($related) {
        FiscalDocumentRelation::query()->create([
            'tenant_id' => $test->tenant->id,
            'source_fiscal_document_id' => $note->id,
            'related_access_key' => str_pad('1', 49, '0', STR_PAD_LEFT),
            'relation_type' => FiscalDocumentRelation::TYPE_CREDIT_NOTE,
            'reason' => 'Devolución',
        ]);
    }

    return $note;
}

it('deja los casilleros netos igual al bruto cuando el período no tiene notas relacionadas', function (): void {
    creditNote($this, related: false);

    $draft = app(BuildForm104Draft::class)->handle($this->company, 2026, 9);
    $lines = $draft->lines;

    expect(adjustmentLine($lines, '411')['unavailable'])->toBeFalse()
        ->and(adjustmentLine($lines, '411')['value_cents'])->toBe(100_000)
        ->and(adjustmentLine($lines, '412')['unavailable'])->toBeTrue()
        ->and(adjustmentLine($lines, '423')['value_cents'])->toBe(15_000)
        ->and(adjustmentLine($lines, '423')['unavailable'])->toBeFalse();
});

it('resta la nota de crédito relacionada de los casilleros netos de ventas', function (): void {
    creditNote($this, related: true, baseCents: 20_000, taxCents: 3_000);

    $draft = app(BuildForm104Draft::class)->handle($this->company, 2026, 9);
    $lines = $draft->lines;

    // 1.000,00 brutos − 200,00 de la nota = 800,00.
    expect(adjustmentLine($lines, '411')['value_cents'])->toBe(80_000)
        ->and(adjustmentLine($lines, '411')['unavailable'])->toBeFalse()
        ->and(adjustmentLine($lines, '411')['requires_signoff'])->toBeTrue()
        ->and(adjustmentLine($lines, '411')['applies_to'])->toBe('ventas');

    // IVA: 150,00 − 30,00 de la nota = 120,00.
    expect(adjustmentLine($lines, '423')['value_cents'])->toBe(12_000)
        ->and(adjustmentLine($lines, '423')['unavailable'])->toBeFalse()
        ->and(adjustmentLine($lines, '423')['applies_to'])->toBe('ventas')
        ->and(adjustmentLine($lines, '423')['note'])->toContain('IVA neto');
});

it('aplica el ajuste de notas a las compras y no mezcla notas sin relación', function (): void {
    creditNote($this, related: false, baseCents: 50_000, taxCents: 7_500);
    creditNote($this, related: true, baseCents: 20_000, taxCents: 3_000);

    $draft = app(BuildForm104Draft::class)->handle($this->company, 2026, 9);
    $lines = $draft->lines;

    // Solo la nota relacionada ajusta: la otra queda para 543/544.
    expect(adjustmentLine($lines, '411')['value_cents'])->toBe(80_000)
        ->and(adjustmentLine($lines, '423')['value_cents'])->toBe(12_000)
        ->and(adjustmentLine($lines, '526')['value_cents'])->toBe(0)
        ->and(adjustmentLine($lines, '526')['applies_to'])->toBe('compras');
});

it('calcula 419 y 429 netos de las notas de crédito relacionadas', function (): void {
    creditNote($this, related: true, baseCents: 20_000, taxCents: 3_000);

    $draft = app(BuildForm104Draft::class)->handle($this->company, 2026, 9);
    $lines = $draft->lines;

    // 409 bruto no resta la nota; 419 y 429 sí.
    expect(adjustmentLine($lines, '409')['value_cents'])->toBe(100_000)
        ->and(adjustmentLine($lines, '419')['value_cents'])->toBe(80_000)
        ->and(adjustmentLine($lines, '419')['unavailable'])->toBeFalse()
        ->and(adjustmentLine($lines, '429')['value_cents'])->toBe(12_000)
        ->and(adjustmentLine($lines, '429')['unavailable'])->toBeFalse();
});

it('aisla los ajustes entre empresas de la misma base', function (): void {
    creditNote($this, related: true, baseCents: 20_000, taxCents: 3_000);

    $otherCompany = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919002',
    ]);

    $draft = app(BuildForm104Draft::class)->handle($otherCompany, 2026, 9);

    // La otra empresa no tiene agregados ni notas relacionadas: su neto es 0, no el ajuste ajeno.
    expect(adjustmentLine($draft->lines, '411')['value_cents'])->toBe(0)
        ->and(adjustmentLine($draft->lines, '411')['unavailable'])->toBeFalse();
});
