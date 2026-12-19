<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\FiscalDocuments\Actions\ConfirmFiscalDocumentItemIvaNature;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItemTax;
use App\Domain\FiscalDocuments\Models\FiscalDocumentTax;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * @param  list<array<string, mixed>>  $lines
 * @return array<string, mixed>
 */
function ivaDraftLine(array $lines, string $field): array
{
    foreach ($lines as $line) {
        if ($line['field'] === $field) {
            return $line;
        }
    }

    throw new RuntimeException("Campo {$field} no presente en el borrador.");
}

/**
 * Crea una línea con su impuesto de IVA al 15 %.
 */
function ivaDraftItem(FiscalDocument $document, int $lineNumber, int $subtotalCents): FiscalDocumentItem
{
    $item = FiscalDocumentItem::query()->create([
        'tenant_id' => $document->tenant_id,
        'fiscal_document_id' => $document->id,
        'line_number' => $lineNumber,
        'description' => "Línea {$lineNumber}",
        'normalized_description' => "LINEA {$lineNumber}",
        'main_code' => "SRV-00{$lineNumber}",
        'quantity' => 1,
        'unit_price' => $subtotalCents / 100,
        'discount' => 0,
        'subtotal_cents' => $subtotalCents,
        'total_cents' => $subtotalCents + (int) round($subtotalCents * 0.15),
        'classification_status' => 'pending',
    ]);

    FiscalDocumentItemTax::query()->create([
        'tenant_id' => $document->tenant_id,
        'fiscal_document_item_id' => $item->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => $subtotalCents,
        'amount_cents' => (int) round($subtotalCents * 0.15),
    ]);

    return $item;
}

function ivaDraftDocument(
    Company $company,
    string $direction,
    int $subtotalCents,
    array $lines = [1],
): FiscalDocument {
    $taxCents = (int) round($subtotalCents * 0.15);

    $document = FiscalDocument::factory()->create([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'direction' => $direction,
        'issue_date' => '2026-09-10',
        'issuer_ruc' => $direction === FiscalDocument::DIRECTION_ISSUED ? $company->ruc : '1758871873001',
        'subtotal_cents' => $subtotalCents,
        'tax_cents' => $taxCents,
        'total_cents' => $subtotalCents + $taxCents,
    ]);

    FiscalDocumentTax::query()->create([
        'tenant_id' => $company->tenant_id,
        'fiscal_document_id' => $document->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => $subtotalCents,
        'amount_cents' => $taxCents,
    ]);

    $share = intdiv($subtotalCents, count($lines));
    $remainder = $subtotalCents - ($share * count($lines));

    foreach ($lines as $index => $lineNumber) {
        $subtotal = $share + ($index === 0 ? $remainder : 0);
        ivaDraftItem($document, (int) $lineNumber, $subtotal);
    }

    return $document;
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'iva-nature-form104']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $role = Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]);
    $this->owner->assignRole($role);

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
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('mantiene pendientes los casilleros de naturaleza hasta confirmar cada línea', function (): void {
    ivaDraftDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 10_000);
    ivaDraftDocument($this->company, FiscalDocument::DIRECTION_RECEIVED, 20_000);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.iva_nature.items_total', 2)
        ->assertJsonPath('data.iva_nature.confirmed', 0)
        ->assertJsonPath('data.iva_nature.pending', 2)
        ->assertJsonPath('data.iva_nature.complete', false)
        ->assertJsonPath('data.iva_nature.pending_base_cents.sales', 10_000)
        ->assertJsonPath('data.iva_nature.pending_base_cents.purchases', 20_000)
        ->assertJsonPath('data.iva_nature.reconciliation.balanced', null);

    $lines = $response->json('data.lines');

    expect(ivaDraftLine($lines, '405')['unavailable'])->toBeTrue()
        ->and(ivaDraftLine($lines, '500')['unavailable'])->toBeTrue()
        ->and(ivaDraftLine($lines, '520')['unavailable'])->toBeTrue();
});

it('alimenta los casilleros del 104 con la naturaleza confirmada y concilia contra la cabecera', function (): void {
    $sales = ivaDraftDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 10_000);
    $purchase = ivaDraftDocument($this->company, FiscalDocument::DIRECTION_RECEIVED, 20_000);

    $confirm = app(ConfirmFiscalDocumentItemIvaNature::class);
    $confirm->handle($sales, 1, 'general', 'Venta local gravada.', $this->owner);
    $confirm->handle($purchase, 1, 'general_with_credit', 'Compra con sustento.', $this->owner);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.iva_nature.items_total', 2)
        ->assertJsonPath('data.iva_nature.confirmed', 2)
        ->assertJsonPath('data.iva_nature.pending', 0)
        ->assertJsonPath('data.iva_nature.complete', true)
        ->assertJsonPath('data.iva_nature.sales.general.base_cents', 10_000)
        ->assertJsonPath('data.iva_nature.sales.general.tax_cents', 1_500)
        ->assertJsonPath('data.iva_nature.purchases.general_with_credit.base_cents', 20_000)
        ->assertJsonPath('data.iva_nature.purchases.general_with_credit.tax_cents', 3_000)
        ->assertJsonPath('data.iva_nature.reconciliation.balanced', true)
        ->assertJsonPath('data.iva_nature.reconciliation.sales.diff_base_cents', 0)
        ->assertJsonPath('data.iva_nature.reconciliation.sales.diff_tax_cents', 0)
        ->assertJsonPath('data.iva_nature.reconciliation.purchases.diff_base_cents', 0)
        ->assertJsonPath('data.iva_nature.reconciliation.purchases.diff_tax_cents', 0);

    $lines = $response->json('data.lines');
    $line500 = ivaDraftLine($lines, '500');
    $line520 = ivaDraftLine($lines, '520');
    $line402 = ivaDraftLine($lines, '402');

    expect($line500['unavailable'])->toBeFalse()
        ->and($line500['value_cents'])->toBe(20_000)
        ->and($line520['unavailable'])->toBeFalse()
        ->and($line520['value_cents'])->toBe(3_000)
        ->and($line402['unavailable'])->toBeFalse()
        ->and($line402['value_cents'])->toBe(0)
        ->and(ivaDraftLine($lines, '501')['value_cents'])->toBe(0)
        ->and(ivaDraftLine($lines, '502')['value_cents'])->toBe(0)
        ->and(ivaDraftLine($lines, '521')['value_cents'])->toBe(0)
        ->and(ivaDraftLine($lines, '522')['value_cents'])->toBe(0)
        ->and(ivaDraftLine($lines, '508')['value_cents'])->toBe(0);
});

it('marca parcial una naturaleza confirmada cuando quedan líneas pendientes', function (): void {
    $sales = ivaDraftDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 10_000, [1, 2]);

    app(ConfirmFiscalDocumentItemIvaNature::class)
        ->handle($sales, 1, 'zero_with_credit', null, $this->owner);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.iva_nature.items_total', 2)
        ->assertJsonPath('data.iva_nature.confirmed', 1)
        ->assertJsonPath('data.iva_nature.pending', 1)
        ->assertJsonPath('data.iva_nature.complete', false)
        ->assertJsonPath('data.iva_nature.reconciliation.balanced', null);

    $lines = $response->json('data.lines');
    $line405 = ivaDraftLine($lines, '405');

    expect($line405['unavailable'])->toBeFalse()
        ->and($line405['value_cents'])->toBe(5_000)
        ->and($line405['incomplete'])->toBeTrue()
        ->and($line405['note'])->toContain('1 ítem')
        ->and(ivaDraftLine($lines, '403')['unavailable'])->toBeTrue()
        ->and(ivaDraftLine($lines, '500')['unavailable'])->toBeTrue();
});
