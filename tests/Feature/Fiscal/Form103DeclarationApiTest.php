<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ComputePeriodAggregates;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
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
    $this->tenant = Tenant::factory()->create(['slug' => 'form-103']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = form103User($this->tenant, MembershipRole::Owner);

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
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('genera el borrador del 103 a partir de retenciones emitidas', function (): void {
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'access_key' => str_repeat('1', 49),
        'issue_date' => '2026-09-10',
        'document_type' => '07',
        'direction' => 'issued',
        'subtotal_cents' => 0,
        'tax_cents' => 0,
        'total_cents' => 0,
    ]);

    RetentionLine::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => 'renta',
        'retention_code' => '312',
        'base_cents' => 5_000,
        'amount_cents' => 50,
        'rate' => 1,
    ]);
    RetentionLine::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => 'IVA',
        'retention_code' => null,
        'base_cents' => 5_000,
        'amount_cents' => 500,
        'rate' => 10,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-103?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.lines.0.retention_code', '312')
        ->assertJsonPath('data.lines.0.retained_cents', 50)
        ->assertJsonPath('data.period.unclassified_retention_lines', 1)
        ->assertJsonCount(1, 'data.lines');

    app(ComputePeriodAggregates::class)->handle($this->company, 2026, 9);

    expect(PeriodAggregate::query()->where('fiscal_period_id', $this->period->id)->count())->toBe(1)
        ->and(PeriodAggregate::query()->where('fiscal_period_id', $this->period->id)->value('retention_cents'))->toBe(50);
});

it('persiste el borrador del 103 como declaración versionada', function (): void {
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'access_key' => str_repeat('2', 49),
        'issue_date' => '2026-09-10',
        'document_type' => '07',
        'direction' => 'issued',
        'subtotal_cents' => 0,
        'tax_cents' => 0,
        'total_cents' => 0,
    ]);

    RetentionLine::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => 'renta',
        'retention_code' => '312',
        'base_cents' => 5_000,
        'amount_cents' => 50,
        'rate' => 1,
    ]);

    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103', [
            'year' => 2026,
            'month' => 9,
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.form_code', '103')
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft');
});

it('recorre el ciclo de vida del 103', function (): void {
    $document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'access_key' => str_repeat('3', 49),
        'issue_date' => '2026-09-10',
        'document_type' => '07',
        'direction' => 'issued',
        'subtotal_cents' => 0,
        'tax_cents' => 0,
        'total_cents' => 0,
    ]);

    RetentionLine::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $document->id,
        'tax_type' => 'renta',
        'retention_code' => '312',
        'base_cents' => 5_000,
        'amount_cents' => 50,
        'rate' => 1,
    ]);

    $declaration = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103/'.$declaration.'/submit')
        ->assertOk()
        ->assertJsonPath('data.status', 'in_review');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103/'.$declaration.'/approve')
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103/'.$declaration.'/file', [
            'filed_reference' => '103-2026-09-0001',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'filed');
});

function form103User(Tenant $tenant, MembershipRole $role): User
{
    $user = User::factory()->create();

    $created = Role::firstOrCreate([
        'name' => $role->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]);

    $user->assignRole($created);

    return $user;
}
