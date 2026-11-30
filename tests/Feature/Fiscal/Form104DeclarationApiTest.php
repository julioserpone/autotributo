<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function declarationAggregate(int $tenantId, int $companyId, int $periodId, array $overrides = []): PeriodAggregate
{
    return PeriodAggregate::query()->create([
        'tenant_id' => $tenantId,
        'company_id' => $companyId,
        'fiscal_period_id' => $periodId,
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
        ...$overrides,
    ]);
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-declaration']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $ownerRole = Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]);
    $this->owner->assignRole($ownerRole);

    $this->assistant = User::factory()->create();
    $assistantRole = Role::firstOrCreate([
        'name' => MembershipRole::Assistant->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]);
    $this->assistant->assignRole($assistantRole);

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

    declarationAggregate($this->tenant->id, $this->company->id, $this->period->id);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('genera y persiste el borrador del 104 con su primera versión', function (): void {
    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.form_code', '104')
        ->assertJsonPath('data.year', 2026)
        ->assertJsonPath('data.month', 9)
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.payload.period.aggregation_status', 'completed');

    $lines = collect($response->json('data.payload.lines'))->keyBy('field');

    expect($lines['401']['value_cents'])->toBe(100_000)
        ->and($lines['421']['value_cents'])->toBe(15_000)
        ->and($lines['564']['unavailable'])->toBeTrue();

    expect(TaxDeclaration::query()->count())->toBe(1);
});

it('regenera el borrador existente sin crear una versión nueva', function (): void {
    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated();

    declarationAggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'base_cents' => 40_000,
        'tax_cents' => 6_000,
    ]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated()
        ->assertJsonPath('data.version', 1);

    $declaration = TaxDeclaration::query()->sole();

    expect($declaration->version)->toBe(1)
        ->and(collect($declaration->payload['lines'])->keyBy('field')['529']['value_cents'])->toBe(6_000);
});

it('crea una versión nueva cuando la anterior ya no es un borrador', function (): void {
    $first = TaxDeclaration::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'form_code' => '104',
        'year' => 2026,
        'month' => 9,
        'version' => 1,
        'status' => DeclarationStatus::Approved,
        'payload' => [],
        'locked_at' => now(),
    ]);

    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
            'reason' => 'Se corrigió una factura de compras del período.',
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.supersedes_id', $first->id);

    expect($first->refresh()->status)->toBe(DeclarationStatus::Superseded);
});

it('exige motivo para generar una versión nueva sobre una declaración cerrada', function (): void {
    TaxDeclaration::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'form_code' => '104',
        'year' => 2026,
        'month' => 9,
        'version' => 1,
        'status' => DeclarationStatus::Approved,
        'payload' => [],
        'locked_at' => now(),
    ]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    expect(TaxDeclaration::query()->count())->toBe(1);
});

it('rechaza generar el borrador cuando el período no tiene comprobantes', function (): void {
    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 3,
        ])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/fiscal-declaration-not-ready');

    expect(TaxDeclaration::query()->count())->toBe(0);
});

it('rechaza generar el borrador cuando la agregación falló', function (): void {
    $this->period->forceFill([
        'aggregation_status' => FiscalPeriod::AGGREGATION_FAILED,
        'aggregation_error' => 'SQLSTATE[23505] clave duplicada',
    ])->save();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/fiscal-declaration-not-ready')
        ->assertJsonPath('detail', 'No se puede generar el borrador: los agregados del período no están completos. SQLSTATE[23505] clave duplicada');
});

it('impide que el asistente genere la declaración', function (): void {
    $this->actingAs($this->assistant)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertForbidden();
});

it('devuelve 404 para una empresa de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['slug' => 'other-form-104-declaration']);

    app(TenantContext::class)->run($otherTenant, function () use ($otherTenant, &$otherCompany): void {
        $otherCompany = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '0990000018002',
        ]);
    });

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertNotFound();
});

it('devuelve la última declaración guardada del período', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declaration?year=2026&month=9')
        ->assertOk()
        ->assertJsonPath('data', null);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated();

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declaration?year=2026&month=9')
        ->assertOk()
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft');
});

it('valida el período al generar la declaración', function (): void {
    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 13,
        ])
        ->assertUnprocessable();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [])
        ->assertUnprocessable();
});
