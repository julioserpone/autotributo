<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Actions\StartSriSync;
use App\Domain\Sri\Contracts\SriRobotGateway;
use App\Domain\Sri\Data\SriRobotDispatch;
use App\Domain\Sri\Data\SriRobotRequest;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Exceptions\SriGatewayException;
use App\Domain\Sri\Jobs\AwaitSriRobotResultJob;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Integrations\Sri\FakeSriRobotGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    RateLimiter::clear('sri:sync:1758871873001');

    $this->tenant = Tenant::factory()->create(['slug' => 'start-sync-branches']);
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1758871873001',
    ]);

    $this->gateway = new FakeSriRobotGateway;
});

afterEach(function (): void {
    $this->context->end();
});

function startBranchRequest(array $periods = ['2026-08'], string $ruc = '1758871873001'): SriRobotRequest
{
    return new SriRobotRequest(ruc: $ruc, periods: $periods, documentTypes: ['01']);
}

function startBranchRun(Company $company, string $key, SriSyncRunStatus $status = SriSyncRunStatus::Invoking): SriSyncRun
{
    return SriSyncRun::query()->create([
        'company_id' => $company->id,
        'status' => $status,
        'date_from' => '2026-08-01',
        'date_to' => '2026-08-31',
        'periods' => ['2026-08'],
        'document_types' => ['01'],
        'idempotency_key' => $key,
        'totals' => [],
    ]);
}

it('rechaza una empresa de otro tenant', function (): void {
    $other = Tenant::factory()->create(['slug' => 'start-sync-other']);
    $this->context->initialize($other);

    expect(fn () => (new StartSriSync($this->gateway))->handle($this->company, startBranchRequest(), 'idem-otro-tenant'))
        ->toThrow(InvalidArgumentException::class, 'tenant activo');

    $this->context->initialize($this->tenant);
});

it('rechaza reutilizar la clave con una solicitud distinta', function (): void {
    $action = new StartSriSync($this->gateway);
    $action->handle($this->company, startBranchRequest(['2026-08']), 'idem-reuso');

    expect(fn () => $action->handle($this->company, startBranchRequest(['2026-07']), 'idem-reuso'))
        ->toThrow(InvalidArgumentException::class, 'otra solicitud');
});

it('marca el run como fallido cuando el robot rechaza la invocación', function (): void {
    $rejecting = new class implements SriRobotGateway
    {
        public function dispatch(SriRobotRequest $request): SriRobotDispatch
        {
            return new SriRobotDispatch('sri-robot', 500);
        }
    };

    expect(fn () => (new StartSriSync($rejecting))->handle($this->company, startBranchRequest(), 'idem-rechazo'))
        ->toThrow(SriGatewayException::class);

    $run = SriSyncRun::query()->where('idempotency_key', 'idem-rechazo')->firstOrFail();

    expect($run->status)->toBe(SriSyncRunStatus::Failed)
        ->and($run->error_code)->toBe('robot_invocation_rejected');
});

it('encola la espera del resultado cuando está configurada', function (): void {
    Queue::fake();
    config(['sri.sync.await_robot_result' => true]);

    (new StartSriSync($this->gateway))->handle($this->company, startBranchRequest(), 'idem-await');

    Queue::assertPushed(AwaitSriRobotResultJob::class);
});

it('valida la longitud de la clave de idempotencia', function (): void {
    $action = new StartSriSync($this->gateway);

    expect(fn () => $action->handle($this->company, startBranchRequest(), '   '))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $action->handle($this->company, startBranchRequest(), str_repeat('a', 65)))
        ->toThrow(InvalidArgumentException::class);
});

it('resuelve un conflicto de unicidad con un run existente', function (): void {
    $existing = startBranchRun($this->company, 'conflicto-mismo');
    $action = new StartSriSync($this->gateway);
    $method = new ReflectionMethod($action, 'resolveUniqueConflict');
    $exception = new UniqueConstraintViolationException('pgsql', 'insert into sri_sync_runs', [], new RuntimeException('dup'));

    $resolved = $method->invoke($action, $this->company, 'conflicto-mismo', $exception);

    expect($resolved->id)->toBe($existing->id);
});

it('rechaza una clave de idempotencia usada por otra empresa', function (): void {
    $other = Tenant::factory()->create(['slug' => 'start-sync-used-elsewhere']);

    $this->context->run($other, function () use ($other): void {
        $company = Company::factory()->create([
            'tenant_id' => $other->id,
            'ruc' => '0999999999001',
        ]);

        startBranchRun($company, 'conflicto-ajeno');
    });

    $action = new StartSriSync($this->gateway);
    $method = new ReflectionMethod($action, 'resolveUniqueConflict');
    $exception = new UniqueConstraintViolationException('pgsql', 'insert', [], new RuntimeException('dup'));

    expect(fn () => $method->invoke($action, $this->company, 'conflicto-ajeno', $exception))
        ->toThrow(InvalidArgumentException::class, 'ya está en uso');
});

it('propaga el conflicto de unicidad cuando no hay un run que lo explique', function (): void {
    $action = new StartSriSync($this->gateway);
    $method = new ReflectionMethod($action, 'resolveUniqueConflict');
    $exception = new UniqueConstraintViolationException('pgsql', 'insert', [], new RuntimeException('dup'));

    expect(fn () => $method->invoke($action, $this->company, 'conflicto-desconocido', $exception))
        ->toThrow(UniqueConstraintViolationException::class);
});
