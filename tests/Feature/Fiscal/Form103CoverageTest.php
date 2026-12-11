<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\Form103Controller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-103-coverage']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = form103CoverageUser($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919002',
    ]);

    app(SyncFiscalCatalogs::class)->handle();
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

function form103CoverageUser(Tenant $tenant): User
{
    $user = User::factory()->create();

    $role = Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]);

    $user->assignRole($role);

    return $user;
}

function form103CoverageStore($test, int $year = 2026, int $month = 9): int
{
    return $test->actingAs($test->owner)
        ->postJson('/api/v1/companies/'.$test->company->public_id.'/form-103', [
            'year' => $year,
            'month' => $month,
        ])
        ->assertCreated()
        ->json('data.id');
}

it('reutiliza el borrador existente al volver a persistir el mismo período', function (): void {
    $first = form103CoverageStore($this);

    $second = form103CoverageStore($this);

    expect($second)->toBe($first);
});

it('exige un motivo antes de reemplazar una declaración bloqueada y luego la marca superseded', function (): void {
    $declaration = form103CoverageStore($this);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103/'.$declaration.'/submit')
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103/'.$declaration.'/approve')
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    $replacement = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103', [
            'year' => 2026,
            'month' => 9,
            'reason' => 'Corrección de retenciones',
        ])
        ->assertCreated()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.status', 'draft')
        ->json('data.id');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-103/declaration?year=2026&month=9')
        ->assertOk()
        ->assertJsonPath('data.id', $replacement)
        ->assertJsonPath('data.history.0.to_status', 'draft');

    expect(TaxDeclaration::query()->findOrFail($declaration)->status->value)
        ->toBe('superseded');
});

it('devuelve null cuando el período aún no tiene declaración', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-103/declaration?year=2026&month=3')
        ->assertOk()
        ->assertJsonPath('data', null);
});

it('valida el formato del período en la consulta de declaración', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-103/declaration?year=1999&month=13')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['year', 'month']);
});

it('responde con problem details cuando la transición no es válida', function (): void {
    $declaration = form103CoverageStore($this);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-103/'.$declaration.'/approve')
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');
});

it('resuelve la empresa por id numérico, public_id y por defecto en el índice sin ruta', function (): void {
    $this->actingAs($this->owner);

    $controller = app(Form103Controller::class);

    $byId = $controller->index(Request::create('/api/v1/form-103?company_id='.$this->company->id.'&year=2026&month=9'));
    expect($byId->getStatusCode())->toBe(200);

    $byPublicId = $controller->index(Request::create('/api/v1/form-103?company_id='.$this->company->public_id.'&year=2026&month=9'));
    expect($byPublicId->getStatusCode())->toBe(200);

    $byDefault = $controller->index(Request::create('/api/v1/form-103?year=2026&month=9'));
    expect($byDefault->getStatusCode())->toBe(200);

    expect(fn () => $controller->index(Request::create('/api/v1/form-103?company_id=no-existe&year=2026&month=9')))
        ->toThrow(NotFoundHttpException::class);
});
