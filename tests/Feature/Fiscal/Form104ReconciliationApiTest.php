<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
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

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-recon']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = reconUser($this->tenant, MembershipRole::Owner);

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

it('no reporta diferencias cuando la declaración coincide con el cálculo', function (): void {
    $declaration = reconDraft($this);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->id.'/reconciliation')
        ->assertOk()
        ->assertJsonPath('data.has_differences', false)
        ->assertJsonPath('data.differences', []);
});

it('reporta diferencias cuando los agregados cambian tras persistir', function (): void {
    $declaration = reconDraft($this);

    // El período se recalcula con una base distinta: la declaración queda desactualizada.
    PeriodAggregate::query()
        ->where('fiscal_period_id', $this->period->id)
        ->update(['base_cents' => 200_000, 'tax_cents' => 30_000]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->id.'/reconciliation')
        ->assertOk();

    expect($response->json('data.has_differences'))->toBeTrue();
    expect($response->json('data.differences'))->not->toBeEmpty();
});

it('bloquea la aprobación cuando hay diferencias sin justificación', function (): void {
    $declaration = reconDraft($this);

    PeriodAggregate::query()
        ->where('fiscal_period_id', $this->period->id)
        ->update(['base_cents' => 200_000, 'tax_cents' => 30_000]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->id.'/submit')
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->id.'/approve')
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    expect($declaration->refresh()->status)->toBe(DeclarationStatus::InReview);
});

it('permite aprobar con justificación cuando hay diferencias', function (): void {
    $declaration = reconDraft($this);

    PeriodAggregate::query()
        ->where('fiscal_period_id', $this->period->id)
        ->update(['base_cents' => 200_000, 'tax_cents' => 30_000]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->id.'/submit')
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->id.'/approve', [
            'reason' => 'Se detectó una factura adicional tras el cierre del período.',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $event = DeclarationStatusEvent::query()->where('tax_declaration_id', $declaration->id)->latest('id')->firstOrFail();

    expect($event->reason)->toBe('Se detectó una factura adicional tras el cierre del período.');
});

it('devuelve 404 al reconciliar una declaración de otra empresa', function (): void {
    $declaration = reconDraft($this);

    $other = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919002',
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$other->public_id.'/form-104/'.$declaration->id.'/reconciliation')
        ->assertNotFound();
});

function reconDraft(object $test): TaxDeclaration
{
    $response = $test->actingAs($test->owner)
        ->postJson('/api/v1/companies/'.$test->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated();

    return TaxDeclaration::query()->findOrFail($response->json('data.id'));
}

function reconUser(Tenant $tenant, MembershipRole $role): User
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
