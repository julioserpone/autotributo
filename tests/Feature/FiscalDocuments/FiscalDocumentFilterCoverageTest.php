<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\FiscalDocumentController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'fiscal-document-filters']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $this->owner->assignRole(Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]));

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018002',
    ]);

    $this->otherCompany = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018003',
    ]);

    $this->invoice = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '01',
        'direction' => FiscalDocument::DIRECTION_RECEIVED,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issue_date' => '2026-09-10',
    ]);

    $this->withholding = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'status' => 'draft',
        'issue_date' => '2026-08-15',
    ]);

    $this->foreign = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->otherCompany->id,
        'document_type' => '01',
        'direction' => FiscalDocument::DIRECTION_RECEIVED,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issue_date' => '2026-07-01',
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('filtra el listado por empresa usando id numérico y public_id', function (): void {
    $byId = $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?filter[company_id]='.$this->otherCompany->id)
        ->assertOk();

    expect(collect($byId->json('data'))->pluck('id')->all())->toBe([$this->foreign->public_id]);

    $byPublicId = $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?filter[company_id]='.$this->company->public_id)
        ->assertOk();

    expect(collect($byPublicId->json('data'))->pluck('id')->all())
        ->toContain($this->invoice->public_id)
        ->toContain($this->withholding->public_id)
        ->not->toContain($this->foreign->public_id);
});

it('filtra el listado por estado, tipo y rango de fechas', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?filter[company_id]='.$this->company->public_id
            .'&filter[status]='.FiscalDocument::STATUS_AUTHORIZED
            .'&filter[document_type]=01'
            .'&filter[date_from]=2026-09-01'
            .'&filter[date_to]=2026-09-30')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$this->invoice->public_id]);
});

it('ignora filtros de tipo o empresa desconocidos', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?filter[company_id]=no-existe&filter[document_type]=ZZ')
        ->assertOk()
        ->assertJsonCount(3, 'data');
});

it('rechaza clasificar una retención con impuesto desconocido', function (): void {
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
        'tax_type' => 'ZZ',
        'retention_code' => null,
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
    ]);

    $this->actingAs($this->owner)
        ->patchJson("/api/v1/fiscal_documents/{$document->public_id}/retentions/{$line->id}", [
            'retention_code' => '303',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('retention_code');
});

it('rechaza un código que no pertenece a ninguna tabla vigente', function (): void {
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

    $this->actingAs($this->owner)
        ->patchJson("/api/v1/fiscal_documents/{$document->public_id}/retentions/{$line->id}", [
            'retention_code' => '999',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('retention_code');
});

it('no busca sustento de un emitido cuyo emisor quedó sin RUC', function (): void {
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_RECEIVED,
        'status' => FiscalDocument::STATUS_AUTHORIZED,
        'issue_date' => '2026-09-10',
    ]);

    $line = RetentionLine::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => '303',
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
        'support_document_type' => '01',
        'document_number' => '001-001-000000123',
    ]);

    // El modelo en memoria simula una fila histórica sin issuer_ruc, que la
    // columna actual no permite persistir.
    $document->issuer_ruc = null;

    $this->actingAs($this->owner);

    expect(fn () => app(FiscalDocumentController::class)->supportingDocument($document, $line))
        ->toThrow(HttpException::class);
});
