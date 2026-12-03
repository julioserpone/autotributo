<?php

declare(strict_types=1);

use App\Domain\Classification\Enums\ClassificationMethod;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItemTax;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'test']);
    app(TenantContext::class)->initialize($this->tenant);

    $user = User::factory()->create();
    $role = Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]);
    $user->assignRole($role);
    $this->owner = $user;

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018001',
    ]);

    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issuer_name' => 'PROVEEDOR UNO S.A.',
    ]);

    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issuer_name' => 'PROVEEDOR DOS S.A.',
    ]);
});

it('lista los comprobantes del tenant activo', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonStructure(['data', 'links', 'meta']);
});

it('filtra por emisor', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?issuer=UNO')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.issuer_name', 'PROVEEDOR UNO S.A.');
});

it('filtra la bandeja por dirección del comprobante', function (): void {
    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'direction' => FiscalDocument::DIRECTION_ISSUED,
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?direction=issued')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.direction', FiscalDocument::DIRECTION_ISSUED);
});

it('descarga el RIDE solo para comprobantes visibles en el tenant', function (): void {
    Storage::fake('sri');
    config(['sri.robot.output_disk' => 'sri']);

    $fiscal_document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'ride_path' => 'dev/0990000018001/2026-09/facturas-emitidas-2026-09-ride/autorizados/'.str_repeat('1', 49).'.pdf',
    ]);
    Storage::disk('sri')->put($fiscal_document->ride_path, '%PDF test ride');

    $this->actingAs($this->owner)
        ->get("/api/v1/fiscal_documents/{$fiscal_document->public_id}/ride")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-disposition', 'attachment; filename='.$fiscal_document->access_key.'.pdf');
});

it('no descarga el RIDE de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($otherTenant);
    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '0990000028001',
    ]);
    $otherDocument = FiscalDocument::factory()->create([
        'tenant_id' => $otherTenant->id,
        'company_id' => $otherCompany->id,
        'ride_path' => 'dev/0990000028001/documento.pdf',
    ]);
    app(TenantContext::class)->initialize($this->tenant);

    $this->actingAs($this->owner)
        ->get("/api/v1/fiscal_documents/{$otherDocument->public_id}/ride")
        ->assertNotFound();
});

it('no expone comprobantes de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($otherTenant);

    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '0990000028001',
    ]);

    FiscalDocument::factory()->create([
        'tenant_id' => $otherTenant->id,
        'company_id' => $otherCompany->id,
        'issuer_name' => 'PROVEEDOR SECRETO S.A.',
    ]);

    app(TenantContext::class)->initialize($this->tenant);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents');

    $response->assertOk();

    $names = collect($response->json('data'))->pluck('issuer_name')->all();

    expect($names)->not->toContain('PROVEEDOR SECRETO S.A.')
        ->and($names)->toHaveCount(2);
});

it('devuelve el detalle con líneas, impuestos y retenciones', function (): void {
    $fiscal_document = FiscalDocument::query()->firstOrFail();

    $this->actingAs($this->owner)
        ->getJson("/api/v1/fiscal_documents/{$fiscal_document->public_id}")
        ->assertOk()
        ->assertJsonPath('data.id', $fiscal_document->public_id);
});

it('devuelve el comprobante de sustento de una retención con su detalle', function (): void {
    $withholding = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'receiver_ruc' => '1758871873001',
    ]);
    $invoice = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '01',
        'establishment' => '001',
        'emission_point' => '001',
        'sequential' => '000000558',
        'issue_date' => '2026-09-10',
        'issuer_ruc' => '1758871873001',
        'issuer_name' => 'PROVEEDOR DE SUSTENTO S.A.',
        'receiver_ruc' => $this->company->ruc,
    ]);
    $retentionLine = RetentionLine::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $withholding->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => '303',
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
        'support_document_type' => '01',
        'document_number' => '001-001-000000558',
        'support_document_date' => '2026-09-10',
    ]);
    FiscalDocumentItem::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $invoice->id,
        'line_number' => 1,
        'description' => 'Servicio de mantenimiento',
        'normalized_description' => 'SERVICIO DE MANTENIMIENTO',
        'quantity' => 1,
        'unit_price' => 100,
        'discount' => 0,
        'subtotal_cents' => 10_000,
        'total_cents' => 11_500,
        'classification_status' => FiscalDocumentItem::STATUS_PENDING,
    ]);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/fiscal_documents/{$withholding->public_id}/retentions/{$retentionLine->id}/supporting-document")
        ->assertOk()
        ->assertJsonPath('data.id', $invoice->public_id)
        ->assertJsonPath('data.number', '001-001-000000558')
        ->assertJsonPath('data.issuer_name', 'PROVEEDOR DE SUSTENTO S.A.')
        ->assertJsonPath('data.items.0.description', 'Servicio de mantenimiento');
});

it('no revela un comprobante de sustento perteneciente a otra empresa', function (): void {
    $withholding = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'receiver_ruc' => '1758871873001',
    ]);
    $retentionLine = RetentionLine::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $withholding->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => '303',
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
        'support_document_type' => '01',
        'document_number' => '001-001-000000558',
        'support_document_date' => '2026-09-10',
    ]);

    $otherTenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($otherTenant);
    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '0990000028001',
    ]);
    FiscalDocument::factory()->create([
        'tenant_id' => $otherTenant->id,
        'company_id' => $otherCompany->id,
        'document_type' => '01',
        'establishment' => '001',
        'emission_point' => '001',
        'sequential' => '000000558',
        'issue_date' => '2026-09-10',
        'issuer_ruc' => '1758871873001',
    ]);
    app(TenantContext::class)->initialize($this->tenant);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/fiscal_documents/{$withholding->public_id}/retentions/{$retentionLine->id}/supporting-document")
        ->assertNotFound();
});

it('expone cada línea con su clasificación y categoría', function (): void {
    $fiscal_document = FiscalDocument::query()->firstOrFail();

    $category = ExpenseCategory::query()->create([
        'code' => 'servicios',
        'name' => 'Servicios profesionales',
        'display_order' => 1,
        'valid_from' => '2024-01-01',
        'source' => 'test',
    ]);

    $item = FiscalDocumentItem::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $fiscal_document->id,
        'line_number' => 1,
        'description' => 'Consultoría contable',
        'normalized_description' => 'CONSULTORIA CONTABLE',
        'quantity' => 1,
        'unit_price' => 100,
        'discount' => 0,
        'subtotal_cents' => 10_000,
        'total_cents' => 11_500,
        'expense_category_id' => $category->id,
        'classification_status' => FiscalDocumentItem::STATUS_AUTO,
    ]);

    Classification::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_item_id' => $item->id,
        'expense_category_id' => $category->id,
        'method' => ClassificationMethod::Rule,
        'confidence' => 1.0,
        'status' => ClassificationStatus::Suggested,
    ]);

    FiscalDocumentItemTax::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_item_id' => $item->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => '15.000000',
        'base_cents' => 10_000,
        'amount_cents' => 1_500,
    ]);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/fiscal_documents/{$fiscal_document->public_id}")
        ->assertOk()
        ->assertJsonPath('data.items.0.description', 'Consultoría contable')
        ->assertJsonPath('data.items.0.taxes.0.sri_percentage_code', '4')
        ->assertJsonPath('data.items.0.taxes.0.amount_cents', 1_500)
        ->assertJsonPath('data.items.0.classification.status', 'auto')
        ->assertJsonPath('data.items.0.classification.method', 'rule')
        ->assertJsonPath('data.items.0.classification.expense_category.name', 'Servicios profesionales');
});

it('devuelve una línea sin clasificar cuando no hay categoría ni sugerencia', function (): void {
    $fiscal_document = FiscalDocument::query()->firstOrFail();

    FiscalDocumentItem::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $fiscal_document->id,
        'line_number' => 2,
        'description' => 'Ítem sin regla',
        'normalized_description' => 'ITEM SIN REGLA',
        'quantity' => 1,
        'unit_price' => 10,
        'discount' => 0,
        'subtotal_cents' => 1_000,
        'total_cents' => 1_000,
        'classification_status' => FiscalDocumentItem::STATUS_PENDING,
    ]);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/fiscal_documents/{$fiscal_document->public_id}")
        ->assertOk()
        ->assertJsonPath('data.items.0.classification.status', 'pending')
        ->assertJsonPath('data.items.0.classification.expense_category', null)
        ->assertJsonPath('data.items.0.classification.method', null)
        ->assertJsonPath('data.items.0.classification.confidence', null);
});

it('permite clasificar una retención usando la tabla vigente para la fecha del comprobante', function (): void {
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issue_date' => '2026-09-10',
    ]);
    $line = RetentionLine::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => null,
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
    ]);
    $rate = fiscalDocumentActiveRetentionRate(RetentionTaxType::IncomeTax, '303', '2');

    $this->actingAs($this->owner)
        ->patchJson("/api/v1/fiscal_documents/{$document->public_id}/retentions/{$line->id}", [
            'retention_code' => $rate->code,
        ])
        ->assertOk()
        ->assertJsonPath('data.retention_code', '303')
        ->assertJsonPath('data.requires_review', false);

    expect($line->refresh()->retention_rate_id)->toBe($rate->id);
});

it('rechaza códigos vigentes cuando el porcentaje no coincide con el RIDE', function (): void {
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issue_date' => '2026-09-10',
    ]);
    $line = RetentionLine::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => null,
        'base_cents' => 10_000,
        'rate' => 3,
        'amount_cents' => 300,
    ]);
    $rate = fiscalDocumentActiveRetentionRate(RetentionTaxType::IncomeTax, '303', '2');

    $this->actingAs($this->owner)
        ->patchJson("/api/v1/fiscal_documents/{$document->public_id}/retentions/{$line->id}", [
            'retention_code' => $rate->code,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('retention_code');

    expect($line->refresh()->retention_code)->toBeNull();
});

it('no permite clasificar retenciones de comprobantes de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($otherTenant);
    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '0990000028001',
    ]);
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $otherTenant->id,
        'company_id' => $otherCompany->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issue_date' => '2026-09-10',
    ]);
    $line = RetentionLine::query()->create([
        'tenant_id' => $otherTenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => null,
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
    ]);
    app(TenantContext::class)->initialize($this->tenant);

    $this->actingAs($this->owner)
        ->patchJson("/api/v1/fiscal_documents/{$document->public_id}/retentions/{$line->id}", [
            'retention_code' => '303',
        ])
        ->assertNotFound();
});

function fiscalDocumentActiveRetentionRate(
    RetentionTaxType $taxType,
    string $code,
    string $rate,
): RetentionRate {
    $table = RetentionRateTable::query()->create([
        'tax_type' => $taxType->value,
        'name' => 'Retenciones de prueba',
        'effective_from' => '2026-01-01',
        'status' => 'active',
    ]);

    return RetentionRate::query()->create([
        'retention_rate_table_id' => $table->id,
        'tax_type' => $taxType->value,
        'code' => $code,
        'rate' => $rate,
        'label' => 'Código de prueba',
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);
}
