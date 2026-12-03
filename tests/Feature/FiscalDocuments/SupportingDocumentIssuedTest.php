<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        'ruc' => '1793212211001',
    ]);
});

it('resuelve el sustento de una retención emitida sin receiver_ruc', function (): void {
    // La retención emitida se crea desde el reporte del portal y no conoce al
    // receptor (receiver_ruc = null); el proveedor está en el docSustento.
    $withholding = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '07',
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'issuer_ruc' => $this->company->ruc,
        'receiver_ruc' => null,
    ]);
    $invoice = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => '01',
        'establishment' => '001',
        'emission_point' => '001',
        'sequential' => '000000558',
        'issue_date' => '2026-11-26',
        'issuer_ruc' => '1791927966001',
        'issuer_name' => 'PROVEEDOR DE SUSTENTO S.A.',
        'receiver_ruc' => $this->company->ruc,
    ]);
    $line = RetentionLine::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $withholding->id,
        'tax_type' => RetentionTaxType::IncomeTax->value,
        'retention_code' => '303',
        'base_cents' => 10_000,
        'rate' => 2,
        'amount_cents' => 200,
        'support_document_type' => '01',
        'document_number' => '001-001-000000558',
        'support_document_date' => '2026-11-26',
    ]);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/fiscal_documents/{$withholding->public_id}/retentions/{$line->id}/supporting-document")
        ->assertOk()
        ->assertJsonPath('data.id', $invoice->public_id);
});
