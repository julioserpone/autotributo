<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\FiscalDocuments\Actions\ConfirmFiscalDocumentItemIvaNature;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\FiscalDocumentTax;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function coverageItem(FiscalDocument $document, int $line, string $suffix): FiscalDocumentItem
{
    return FiscalDocumentItem::query()->create([
        'tenant_id' => $document->tenant_id,
        'fiscal_document_id' => $document->id,
        'line_number' => $line,
        'description' => "Descripción privada {$suffix}",
        'normalized_description' => mb_strtoupper("DESCRIPCION PRIVADA {$suffix}"),
        'main_code' => 'SRV-'.$suffix,
        'quantity' => 1,
        'unit_price' => 100,
        'discount' => 0,
        'subtotal_cents' => 10_000,
        'total_cents' => 11_500,
        'classification_status' => FiscalDocumentItem::STATUS_PENDING,
    ]);
}

function coverageDocument(Company $company, string $direction, string $suffix): FiscalDocument
{
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'direction' => $direction,
        'issue_date' => '2026-09-10',
        'issuer_ruc' => $direction === FiscalDocument::DIRECTION_ISSUED ? $company->ruc : '1758871873001',
        'subtotal_cents' => 10_000,
        'tax_cents' => 1_500,
        'total_cents' => 11_500,
    ]);

    FiscalDocumentTax::query()->create([
        'tenant_id' => $company->tenant_id,
        'fiscal_document_id' => $document->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 10_000,
        'amount_cents' => 1_500,
    ]);

    coverageItem($document, 1, $suffix);

    return $document;
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-coverage']);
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
        'legal_name' => 'Empresa Privada Cobertura Cía. Ltda.',
    ]);

    app(SyncFiscalCatalogs::class)->handle();

    $this->period = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 9,
        'status' => 'open',
        'opened_at' => now(),
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);

    PeriodAggregate::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'fiscal_period_id' => $this->period->id,
        'direction' => 'sales',
        'document_type' => SriDocumentType::FiscalDocument->value,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 10_000,
        'tax_cents' => 1_500,
        'retention_cents' => 0,
        'documents_count' => 1,
        'computed_at' => now(),
    ]);

    PeriodAggregate::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'fiscal_period_id' => $this->period->id,
        'direction' => 'purchases',
        'document_type' => SriDocumentType::FiscalDocument->value,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 20_000,
        'tax_cents' => 3_000,
        'retention_cents' => 0,
        'documents_count' => 1,
        'computed_at' => now(),
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('devuelve la cobertura agregada del borrador sin PII', function (): void {
    $sales = coverageDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 'VENTA');
    coverageDocument($this->company, FiscalDocument::DIRECTION_RECEIVED, 'COMPRA');

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/coverage?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.source', 'draft')
        ->assertJsonPath('data.company.public_id', $this->company->public_id)
        ->assertJsonMissingPath('data.company.legal_name')
        ->assertJsonMissingPath('data.company.ruc')
        ->assertJsonPath('data.documents.items_total', 2)
        ->assertJsonPath('data.documents.items_iva_nature_pending', 2)
        ->assertJsonPath('data.documents.items_classification_pending', 2)
        ->assertJsonPath('data.closure.ready', false);

    $body = $response->getContent();
    expect($body)->not->toContain('Empresa Privada Cobertura')
        ->and($body)->not->toContain('Descripción privada')
        ->and($body)->not->toContain('1790016919001');

    $blockers = $response->json('data.closure.blockers');
    expect($blockers)->toContain('iva_nature_pending')
        ->and($blockers)->toContain('classification_pending')
        ->and($blockers)->toContain('provisional_lines')
        ->and($blockers)->toContain('lines_without_source');

    $summary = $response->json('data.summary');
    expect($summary['provisional'])->toBeGreaterThan(0)
        ->and($summary['no_source'])->toBeGreaterThan(0)
        ->and($summary['total_lines'])->toBe($summary['calculated'] + $summary['provisional'] + $summary['manual'] + $summary['no_source'] + $summary['not_applicable']);

    $lines = collect($response->json('data.lines'))->keyBy('field');
    expect($lines['500']['status'])->toBe('no_source')
        ->and($lines['500']['missing'])->toContain('iva_nature_pending')
        ->and($lines['401']['status'])->toBe('provisional');

    expect($response->json('data.rates'))->toHaveCount(2)
        ->and($response->json('data.gaps'))->not->toBeEmpty();
});

it('clasifica los casilleros confirmados manualmente como manuales', function (): void {
    coverageDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 'VENTA');

    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/564', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 0,
            'reason' => 'Sin crédito en el período.',
        ])
        ->assertOk();

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/coverage?year=2026&month=9');

    $lines = collect($response->json('data.lines'))->keyBy('field');

    expect($lines['564']['status'])->toBe('manual')
        ->and($lines['564']['overridden'])->toBeTrue()
        ->and($lines['564']['missing'])->toBe([]);
});

it('devuelve 404 para una empresa de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['slug' => 'form-104-coverage-other']);
    app(TenantContext::class)->initialize($otherTenant);
    $other = Company::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherPublicId = $other->public_id;

    app(TenantContext::class)->initialize($this->tenant);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$otherPublicId.'/form-104/coverage?year=2026&month=9')
        ->assertNotFound();
});

it('diagnostica una declaración persistida y la compara con el borrador actual', function (): void {
    coverageDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 'VENTA');
    $purchase = coverageDocument($this->company, FiscalDocument::DIRECTION_RECEIVED, 'COMPRA');

    $declarationId = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated()
        ->json('data.id');

    app(ConfirmFiscalDocumentItemIvaNature::class)
        ->handle($purchase, 1, 'general_with_credit', 'Compra local confirmada.', $this->owner);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declarations/'.$declarationId.'/coverage');

    $response->assertOk()
        ->assertJsonPath('data.source', 'declaration')
        ->assertJsonPath('data.declaration.id', $declarationId)
        ->assertJsonPath('data.declaration.version', 1)
        ->assertJsonPath('data.comparison.has_differences', true);

    $differences = collect($response->json('data.comparison.differences'))->keyBy('field');

    expect($differences->has('500'))->toBeTrue()
        ->and($response->json('data.company.public_id'))->toBe($this->company->public_id)
        ->and($response->getContent())->not->toContain('Descripción privada');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declarations/999999/coverage')
        ->assertNotFound();

    $this->artisan('fiscal:form104-coverage', [
        '--company' => $this->company->public_id,
        '--declaration' => $declarationId,
        '--json' => true,
    ])
        ->expectsOutputToContain('"source":"declaration"')
        ->expectsOutputToContain('"has_differences":true')
        ->assertFailed();
});

it('expone la cobertura agregada por el comando CLI con salida JSON', function (): void {
    coverageDocument($this->company, FiscalDocument::DIRECTION_ISSUED, 'VENTA');

    $this->artisan('fiscal:form104-coverage', [
        '--company' => $this->company->public_id,
        '--period' => '2026-09',
        '--json' => true,
    ])
        ->expectsOutputToContain('"source":"draft"')
        ->expectsOutputToContain('"summary"')
        ->doesntExpectOutputToContain('Empresa Privada Cobertura')
        ->assertFailed();

    $this->artisan('fiscal:form104-coverage', [
        '--company' => 'no-existe',
        '--period' => '2026-09',
    ])->assertFailed();
});
