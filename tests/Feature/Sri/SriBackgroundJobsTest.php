<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Jobs\AwaitSriRobotResultJob;
use App\Domain\Sri\Jobs\ImportSriIssuedChunkJob;
use App\Domain\Sri\Jobs\ProcessSriRunJob;
use App\Domain\Tenancy\Exceptions\TenantContextNotSet;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sri\AccessKeyFactory;
use Tests\Support\Sri\ReconcileFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev', 'sri.sync.import_queue' => 'sri']);

    $this->tenant = Tenant::factory()->create();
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

/**
 * Cola el job en el worker simulado para que `release()` no falle.
 */
function attachFakeQueueJob(object $job): void
{
    $queueJob = Mockery::mock(QueueJob::class);
    $queueJob->shouldReceive('release')->zeroOrMoreTimes();
    $queueJob->shouldReceive('attempts')->andReturn(1);

    $job->job = $queueJob;
}

it('AwaitSriRobotResultJob despacha el parseo cuando el robot ya publicó el paquete', function (): void {
    $key = AccessKeyFactory::make(date: '15092026');
    $run = ReconcileFixtures::run($this->company);

    ReconcileFixtures::putPeriod($this->company, '2026-09', SriDocumentType::FiscalDocument, $key."\n", [$key]);

    Queue::fake();

    (new AwaitSriRobotResultJob($run->id))->handle();

    expect($run->fresh()->status)->toBe(SriSyncRunStatus::Parsing);

    Queue::assertPushed(ProcessSriRunJob::class);
});

it('AwaitSriRobotResultJob reintenta mientras el robot no publica nada', function (): void {
    $run = ReconcileFixtures::run($this->company);

    $job = new AwaitSriRobotResultJob($run->id, attemptsRemaining: 3);
    attachFakeQueueJob($job);

    $job->handle();

    expect($job->attemptsRemaining)->toBe(2)
        ->and($run->fresh()->status)->toBe(SriSyncRunStatus::Invoking);
});

it('AwaitSriRobotResultJob cierra el run como huérfano al agotar los reintentos', function (): void {
    $run = ReconcileFixtures::run($this->company);

    $job = new AwaitSriRobotResultJob($run->id, attemptsRemaining: 1);
    attachFakeQueueJob($job);

    $this->travel(2)->hours();
    $job->handle();

    expect($run->fresh()->status)->toBe(SriSyncRunStatus::Failed)
        ->and($run->fresh()->error_code)->toBe('robot_timeout');
});

it('AwaitSriRobotResultJob ignora runs inexistentes o cerrados', function (): void {
    (new AwaitSriRobotResultJob(9_999))->handle();

    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Completed);

    Queue::fake();
    (new AwaitSriRobotResultJob($run->id))->handle();

    Queue::assertNothingPushed();
});

it('AwaitSriRobotResultJob calcula reintentos y la cola a partir de la configuración', function (): void {
    config(['sri.sync.import_queue' => 'sri-extra']);

    $job = new AwaitSriRobotResultJob(1, attemptsRemaining: 5);

    expect($job->tries)->toBe(6)
        ->and($job->queue)->toBe('sri-extra');
});

it('ImportSriIssuedChunkJob no hace nada si el run no existe en el tenant', function (): void {
    $job = new ImportSriIssuedChunkJob(9_999, '2026-09', []);

    $job->handle();
})->throwsNoExceptions();

it('ImportSriIssuedChunkJob omite el lote si el run ya no está en parsing', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Completed);

    $job = new ImportSriIssuedChunkJob($run->id, '2026-09', []);

    $job->handle();
})->throwsNoExceptions();

it('ImportSriIssuedChunkJob importa las filas emitidas del lote', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Parsing);

    $key = AccessKeyFactory::make(date: '15092026');

    $row = new SriIssuedReportRow(
        accessKey: $key,
        documentType: SriDocumentType::FiscalDocument,
        status: SriIssuedStatus::Authorized,
        issueDate: '2026-09-15',
        authorizationDate: null,
        environment: '2',
        establishment: '001',
        emissionPoint: '001',
        sequential: '000000001',
        subtotalCents: 1_000,
        taxCents: 150,
        totalCents: 1_150,
        ridePath: null,
        reportData: [],
    );

    $job = new ImportSriIssuedChunkJob($run->id, '2026-09', [$row]);

    expect($job->tries)->toBe(3)
        ->and($job->queue)->toBe('sri');

    $job->handle();

    $fresh = $run->fresh();

    expect($fresh->files()->count())->toBeGreaterThanOrEqual(1)
        ->and($fresh->totals)->toMatchArray([
            'found' => 1,
            'imported' => 1,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'from_s3' => 1,
            'from_sri' => 0,
        ]);
});

it('ImportSriIssuedChunkJob registra el fallo cuando agota reintentos', function (): void {
    (new ImportSriIssuedChunkJob(1, '2026-09', []))->failed(new RuntimeException('boom'));
})->throwsNoExceptions();

it('los jobs tenant-aware fallan ruidosamente sin contexto activo', function (): void {
    $this->context->end();

    (new AwaitSriRobotResultJob(1))->handle();
})->throws(TenantContextNotSet::class);

it('el constructor de ImportSriIssuedChunkJob respeta la configuración', function (): void {
    config(['sri.sync.import_tries' => 7, 'sri.sync.import_timeout' => 10]);

    $job = new ImportSriIssuedChunkJob(1, '2026-09', []);

    expect($job->tries)->toBe(7)
        ->and($job->timeout)->toBe(30);
});
