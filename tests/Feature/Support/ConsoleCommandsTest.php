<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    $this->tenant = Tenant::factory()->create(['slug' => 'coverage-commands']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018001',
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('sri:parse-run falla cuando el run no está en un estado procesable', function (): void {
    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Completed,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'coverage-completed',
        'totals' => [],
    ]);

    $this->artisan('sri:parse-run', ['run' => $run->public_id])
        ->expectsOutputToContain('solo se procesan runs en parsing')
        ->assertFailed();
});

it('sri:retry-issued-import falla cuando el run no existe', function (): void {
    $this->artisan('sri:retry-issued-import', ['run' => 'no-existe'])
        ->expectsOutput('El run indicado no existe.')
        ->assertFailed();
});

it('sri:retry-issued-import rechaza un run de otro tenant', function (): void {
    $other = Tenant::factory()->create(['slug' => 'other-tenant']);
    $foreignCompany = Company::factory()->create(['tenant_id' => $other->id]);

    $run = SriSyncRun::query()->withoutGlobalScopes()->create([
        'tenant_id' => $other->id,
        'company_id' => $foreignCompany->id,
        'status' => SriSyncRunStatus::Failed,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'foreign-run',
        'totals' => [],
    ]);

    $this->artisan('sri:retry-issued-import', ['run' => $run->public_id])
        ->expectsOutput('El run indicado no existe.')
        ->assertFailed();
});

it('fiscal:compute-aggregates avisa cuando no hay empresas', function (): void {
    $this->company->delete();

    $this->artisan('fiscal:compute-aggregates')
        ->expectsOutputToContain('No se encontraron empresas.')
        ->assertSuccessful();
});

it('fiscal:compute-aggregates informa empresas sin comprobantes', function (): void {
    $this->artisan('fiscal:compute-aggregates', ['--company' => $this->company->public_id])
        ->expectsOutputToContain('sin comprobantes.')
        ->assertSuccessful();
});

it('fiscal:compute-aggregates falla con un período inválido', function (): void {
    $this->artisan('fiscal:compute-aggregates', [
        '--company' => $this->company->public_id,
        '--period' => '2026',
    ])
        ->expectsOutputToContain('período inválido')
        ->assertFailed();
});
it('sri:import-run falla cuando el run no existe', function (): void {
    $this->artisan('sri:import-run', ['run' => 'no-existe'])
        ->expectsOutput('El run indicado no existe.')
        ->assertFailed();
});

it('sri:import-run avisa cuando el run no está en un estado importable', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Completed,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'import-run-final',
        'totals' => [],
    ]);

    $this->artisan('sri:import-run', ['run' => (string) $run->id])
        ->expectsOutputToContain('solo se importan runs')
        ->assertFailed();
});

it('sri:recover-run falla cuando el run no existe', function (): void {
    $this->artisan('sri:recover-run', ['run' => 'no-existe'])
        ->expectsOutput('El run indicado no existe.')
        ->assertFailed();
});

it('sri:recover-run solo reconcilia con --no-import', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'recover-no-import',
        'totals' => [],
    ]);

    $this->artisan('sri:recover-run', ['run' => $run->public_id, '--no-import' => true])
        ->assertSuccessful();
});

it('sri:recover-run avisa cuando el período todavía no está completo', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'recover-incomplete',
        'totals' => [],
    ]);

    $this->artisan('sri:recover-run', ['run' => $run->public_id])
        ->expectsOutputToContain('todavía no está completo en S3')
        ->assertFailed();
});
