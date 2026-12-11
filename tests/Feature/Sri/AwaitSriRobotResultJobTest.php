<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Jobs\AwaitSriRobotResultJob;
use App\Domain\Sri\Jobs\ProcessSriRunJob;
use App\Domain\Tenancy\Exceptions\TenantContextNotSet;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sri\AccessKeyFactory;
use Tests\Support\Sri\ReconcileFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev', 'sri.sync.await_robot_delay_seconds' => 10]);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00'));

    $this->tenant = Tenant::factory()->create(['slug' => 'await-robot']);
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1758871873001',
    ]);
});

afterEach(function (): void {
    $this->context->end();
});

it('no hace nada si el run ya no existe o está inactivo', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Completed);

    (new AwaitSriRobotResultJob($run->id))->handle();

    expect(true)->toBeTrue();
});

it('no hace nada si el run no está en invoking ni downloading', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Parsing);

    (new AwaitSriRobotResultJob($run->id))->handle();

    expect($run->fresh()->status)->toBe(SriSyncRunStatus::Parsing);
});

it('avanza a parsing y despacha el procesamiento cuando el paquete ya está en S3', function (): void {
    Bus::fake();

    $key = AccessKeyFactory::make(sequential: '000000001');
    ReconcileFixtures::putPeriod($this->company, '2026-09', SriDocumentType::FiscalDocument, $key."\n", [$key]);

    $template = (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml');
    ReconcileFixtures::putXml($this->company, '2026-09', $key, str_replace('{{CLAVE}}', $key, $template));

    $run = ReconcileFixtures::run($this->company);

    (new AwaitSriRobotResultJob($run->id))->handle();

    expect($run->fresh()->status)->toBe(SriSyncRunStatus::Parsing);
    Bus::assertDispatched(ProcessSriRunJob::class);
});

it('se re-encola con retardo mientras el robot sigue trabajando', function (): void {
    $run = ReconcileFixtures::run($this->company);

    $job = new AwaitSriRobotResultJob($run->id, attemptsRemaining: 5);
    $job->handle();

    expect($job->attemptsRemaining)->toBe(4)
        ->and($run->fresh()->status)->toBe(SriSyncRunStatus::Invoking);
});

it('marca el run como stale cuando se agotan los intentos', function (): void {
    $run = ReconcileFixtures::run($this->company);

    // El run lleva más de 30 minutos sin avanzar: Supervisión lo cierra.
    $this->travel(45)->minutes();

    $job = new AwaitSriRobotResultJob($run->id, attemptsRemaining: 1);
    $job->handle();

    $fresh = $run->fresh();

    expect($fresh->status->isFinal())->toBeTrue()
        ->and($fresh->error_code)->toBe('robot_timeout');
});

it('exige un contexto de tenant activo', function (): void {
    $this->context->end();

    expect(fn (): mixed => (new AwaitSriRobotResultJob(1))->handle())
        ->toThrow(TenantContextNotSet::class);
});
