<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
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
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-lifecycle']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = lifecycleUser($this->tenant, MembershipRole::Owner);
    $this->accountant = lifecycleUser($this->tenant, MembershipRole::Accountant);
    $this->assistant = lifecycleUser($this->tenant, MembershipRole::Assistant);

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

it('recorre el ciclo completo de la declaración y deja historial', function (): void {
    $declaration = lifecycleDraft($this);

    $this->actingAs($this->accountant)
        ->postJson(lifecycleUrl($this->company, $declaration, 'submit'))
        ->assertOk()
        ->assertJsonPath('data.status', 'in_review');

    $this->actingAs($this->accountant)
        ->postJson(lifecycleUrl($this->company, $declaration, 'approve'))
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.status_label', 'Aprobada');

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'file'), [
            'filed_reference' => '104-2026-09-000123',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'filed')
        ->assertJsonPath('data.filed_reference', '104-2026-09-000123');

    $declaration->refresh();

    expect($declaration->status)->toBe(DeclarationStatus::Filed)
        ->and($declaration->approved_at)->not->toBeNull()
        ->and($declaration->filed_at)->not->toBeNull()
        ->and($declaration->checksum)->toHaveLength(64);

    $history = $declaration->statusEvents()->get();

    expect($history)->toHaveCount(4)
        ->and($history->pluck('to_status')->map->value->all())
        ->toBe(['draft', 'in_review', 'approved', 'filed'])
        ->and($history->last()->user_id)->toBe($this->owner->id);
});

it('rechaza transiciones fuera de orden', function (): void {
    $declaration = lifecycleDraft($this);

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'approve'))
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'file'), [
            'filed_reference' => 'X',
        ])
        ->assertStatus(409);
});

it('exige motivo para devolver una declaración a borrador', function (): void {
    $declaration = lifecycleDraft($this);

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'submit'))
        ->assertOk();

    $this->actingAs($this->accountant)
        ->postJson(lifecycleUrl($this->company, $declaration, 'request-changes'))
        ->assertStatus(422);

    $this->actingAs($this->accountant)
        ->postJson(lifecycleUrl($this->company, $declaration, 'request-changes'), [
            'reason' => 'Falta la retención de un proveedor.',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'draft');

    $last = DeclarationStatusEvent::query()->orderByDesc('id')->firstOrFail();

    expect($last->from_status)->toBe(DeclarationStatus::InReview)
        ->and($last->to_status)->toBe(DeclarationStatus::Draft)
        ->and($last->reason)->toBe('Falta la retención de un proveedor.');
});

it('exige referencia al registrar la presentación', function (): void {
    $declaration = lifecycleDraft($this);

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'submit'))
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'approve'))
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'file'))
        ->assertStatus(422);

    expect($declaration->refresh()->status)->toBe(DeclarationStatus::Approved);
});

it('congela el contenido de una declaración aprobada', function (): void {
    $declaration = lifecycleDraft($this);

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'submit'))
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson(lifecycleUrl($this->company, $declaration, 'approve'))
        ->assertOk();

    $declaration->refresh();

    expect(fn () => $declaration->forceFill(['payload' => ['manipulado' => true]])->save())
        ->toThrow(DeclarationLifecycleViolation::class);

    expect($declaration->refresh()->payload)->not->toHaveKey('manipulado');
});

it('impide que el asistente mueva el ciclo de vida pero le permite leerlo', function (): void {
    $declaration = lifecycleDraft($this);

    $this->actingAs($this->assistant)
        ->postJson(lifecycleUrl($this->company, $declaration, 'submit'))
        ->assertForbidden();

    $this->actingAs($this->assistant)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declaration?year=2026&month=9')
        ->assertOk()
        ->assertJsonPath('data.status', 'draft');
});

it('devuelve 404 cuando la declaración pertenece a otra empresa del tenant', function (): void {
    $declaration = lifecycleDraft($this);

    $other = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919002',
    ]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$other->public_id.'/form-104/'.$declaration->id.'/submit')
        ->assertNotFound();
});

it('devuelve 404 para una declaración de otro tenant', function (): void {
    $declaration = lifecycleDraft($this);

    $otherTenant = Tenant::factory()->create(['slug' => 'other-form-104-lifecycle']);

    app(TenantContext::class)->run($otherTenant, function () use ($otherTenant, &$otherCompany): void {
        $otherCompany = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '0990000018002',
        ]);
    });

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104/'.$declaration->id.'/submit')
        ->assertNotFound();
});

/**
 * Crea un borrador persistido para el período de la prueba.
 */
function lifecycleDraft(object $test): TaxDeclaration
{
    $response = $test->actingAs($test->owner)
        ->postJson('/api/v1/companies/'.$test->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated();

    return TaxDeclaration::query()->findOrFail($response->json('data.id'));
}

function lifecycleUrl(Company $company, TaxDeclaration $declaration, string $action): string
{
    return '/api/v1/companies/'.$company->public_id.'/form-104/'.$declaration->id.'/'.$action;
}

function lifecycleUser(Tenant $tenant, MembershipRole $role): User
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
