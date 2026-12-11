<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\PeriodAggregateController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'period-aggregate-failure']);

    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $this->owner->assignRole(Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]));
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('responde 500 con el estado fallido cuando el recálculo lanza una excepción', function (): void {
    Gate::before(static fn (): bool => true);

    $phantom = new Tenant;
    $phantom->id = 999999;
    $phantom->slug = 'phantom';
    app(TenantContext::class)->initialize($phantom);

    $company = Company::factory()->make([
        'tenant_id' => 999999,
        'ruc' => '1790016919003',
    ]);
    $company->id = 42;

    $this->actingAs($this->owner);

    $request = Request::create(
        '/api/v1/companies/42/period-aggregates/recompute',
        'POST',
        ['year' => 2026, 'month' => 1],
    );

    $response = app(PeriodAggregateController::class)->recompute($request, $company);

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getData(true)['meta']['period']['aggregation_status'])
        ->toBe('failed')
        ->and($response->getData(true)['meta']['period']['aggregation_error'])
        ->not->toBeNull();
});
