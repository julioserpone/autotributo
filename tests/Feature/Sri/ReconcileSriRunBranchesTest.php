<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Actions\ReconcileSriRun;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sri\ReconcileFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    $this->tenant = Tenant::factory()->create(['slug' => 'reconcile-branches']);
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

function reconcileBranchManifest(Company $company, SriSyncRun $run, string $period, array $overrides = []): array
{
    $manifest = ReconcileFixtures::manifest(
        $company,
        $period,
        SriDocumentType::FiscalDocument,
        "contenido del TXT\n",
        [str_repeat('1', 49)],
    );

    $manifest['ejecucion'] = array_merge([
        'origen' => 'autotributo',
        'run_id' => $run->public_id,
        'estado' => 'ok',
    ], $overrides);

    return $manifest;
}

function reconcileBranchPut(Company $company, string $period, array $manifest): void
{
    Storage::disk('sri')->put(
        ReconcileFixtures::path($company, $period)->manifest(),
        json_encode($manifest, JSON_THROW_ON_ERROR),
    );
}

it('no toca un run inactivo ni uno en cola', function (): void {
    $action = app(ReconcileSriRun::class);

    $completed = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Completed);

    expect($action->handle($completed))->id->toBe($completed->id)
        ->and($action->handle($completed)->files()->count())->toBe(0);
});

it('devuelve el run sin períodos cuando el rango no genera meses', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'date_from' => '2026-10-01',
        'date_to' => '2026-09-30',
        'periods' => [],
        'document_types' => ['01'],
        'idempotency_key' => 'empty-periods',
        'totals' => [],
    ]);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Invoking)
        ->and($result->files()->count())->toBe(0);
});

it('registra un manifiesto con JSON inválido', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $path = ReconcileFixtures::path($this->company, '2026-09');
    Storage::disk('sri')->put($path->manifest(), '{invalido');

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading);

    $file = $result->files()->where('s3_key', $path->manifest())->firstOrFail();

    expect($file->status)->toBe(SriSyncRunFileStatus::Invalid)
        ->and($file->error_message)->toContain('JSON válido');
});

it('registra un manifiesto que no es un objeto JSON', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $path = ReconcileFixtures::path($this->company, '2026-09');
    Storage::disk('sri')->put($path->manifest(), '"texto plano"');

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->where('s3_key', $path->manifest())->firstOrFail()->error_message)
        ->toContain('objeto JSON');
});

it('no consume un manifiesto de una ejecución manual', function (): void {
    $run = ReconcileFixtures::run($this->company);

    reconcileBranchPut(
        $this->company,
        '2026-09',
        reconcileBranchManifest($this->company, $run, '2026-09', ['origen' => 'manual']),
    );

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->count())->toBe(0);
});

it('descarta un manifiesto con event_id de otra ejecución del mismo run', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $run->callback_event_id = 'evt-run';
    $run->save();

    reconcileBranchPut(
        $this->company,
        '2026-09',
        reconcileBranchManifest($this->company, $run, '2026-09', ['event_id' => 'evt-otro']),
    );

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->count())->toBe(0);
});

it('marca inválido un manifiesto cuya lista de descargas no es un arreglo', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $manifest = reconcileBranchManifest($this->company, $run, '2026-09');
    $manifest['descargas'] = 'no-es-una-lista';

    reconcileBranchPut($this->company, '2026-09', $manifest);

    $result = app(ReconcileSriRun::class)->handle($run);
    $path = ReconcileFixtures::path($this->company, '2026-09');

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->where('s3_key', $path->manifest())->firstOrFail()->status)
        ->toBe(SriSyncRunFileStatus::Invalid);
});

it('completa el período con una lista de descargas vacía', function (): void {
    // `descargas: []` no es un manifiesto corrupto: el robot terminó el período
    // sin comprobantes. La recuperación decide el cierre con `no_documents`.
    $run = ReconcileFixtures::run($this->company);
    $manifest = reconcileBranchManifest($this->company, $run, '2026-09');
    $manifest['descargas'] = [];

    reconcileBranchPut($this->company, '2026-09', $manifest);

    $result = app(ReconcileSriRun::class)->handle($run);
    $path = ReconcileFixtures::path($this->company, '2026-09');

    expect($result->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($result->files()->where('s3_key', $path->manifest())->firstOrFail()->status)
        ->toBe(SriSyncRunFileStatus::Available);
});

it('ignora entradas de descarga con tipo de documento desconocido', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $manifest = reconcileBranchManifest($this->company, $run, '2026-09');
    $manifest['descargas'] = [['tipo' => '99', 'bytes' => 3]];

    reconcileBranchPut($this->company, '2026-09', $manifest);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading);
});

it('no cierra un run de emitidos cuando la entrada no trae estado', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Downloading);
    $run->flow = SriSyncFlow::Issued;
    $run->save();

    $manifest = reconcileBranchManifest($this->company, $run, '2026-09');
    $manifest['descargas'] = [];
    $manifest['emitidas'] = ['descargas' => [['tipo' => '01']]];

    reconcileBranchPut($this->company, '2026-09', $manifest);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading);
});

function reconcileIssuedPackage(Company $company, SriSyncRun $run, string $period, bool $withRide): array
{
    $path = ReconcileFixtures::path($company, $period);
    $type = SriDocumentType::FiscalDocument;
    $status = SriIssuedStatus::Authorized;
    $key = str_repeat('1', 49);
    $txt = "contenido emitido\n";

    Storage::disk('sri')->put($path->textReport($type, SriSyncFlow::Issued, $status), $txt);
    Storage::disk('sri')->put(
        $path->accessKeys($type, SriSyncFlow::Issued, $status),
        json_encode([
            'ambiente' => 'dev',
            'ruc' => $company->ruc,
            'periodo' => $period,
            'tipo' => $type->value,
            'archivo' => basename($path->textReport($type, SriSyncFlow::Issued, $status)),
            'total' => 1,
            'clavesAcceso' => [$key],
            'flujo' => 'emitidos',
            'estado' => $status->value,
        ], JSON_THROW_ON_ERROR),
    );

    $ride = $path->ride($type, $status, $key);

    if ($withRide) {
        Storage::disk('sri')->put($ride, '%PDF-1.4');
    }

    $manifest = reconcileBranchManifest($company, $run, $period);
    $manifest['descargas'] = [];
    $manifest['emitidas'] = ['descargas' => [[
        'tipo' => $type->value,
        'estado' => $status->value,
        'bytes' => strlen($txt),
        'rutasRide' => [$ride],
        'totalRides' => 1,
    ]]];

    reconcileBranchPut($company, $period, $manifest);

    return ['ride' => $ride];
}

it('reconcilia el paquete de emitidos con su RIDE y cierra en parsing', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Downloading);
    $run->flow = SriSyncFlow::Issued;
    $run->issued_states = ['AUT'];
    $run->save();

    $package = reconcileIssuedPackage($this->company, $run, '2026-09', true);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($result->files()->where('s3_key', $package['ride'])->firstOrFail()->status)
        ->toBe(SriSyncRunFileStatus::Available);
});

it('no bloquea la importación de emitidos si falta un RIDE', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Downloading);
    $run->flow = SriSyncFlow::Issued;
    $run->issued_states = ['AUT'];
    $run->save();

    $package = reconcileIssuedPackage($this->company, $run, '2026-09', false);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($result->files()->where('s3_key', $package['ride'])->firstOrFail()->status)
        ->toBe(SriSyncRunFileStatus::Missing);
});

it('marca inválido el JSON de claves de emitidos sin flujo ni estado', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Downloading);
    $run->flow = SriSyncFlow::Issued;
    $run->issued_states = ['AUT'];
    $run->save();

    $package = reconcileIssuedPackage($this->company, $run, '2026-09', true);
    $path = ReconcileFixtures::path($this->company, '2026-09');

    Storage::disk('sri')->put(
        $path->accessKeys(SriDocumentType::FiscalDocument, SriSyncFlow::Issued, SriIssuedStatus::Authorized),
        json_encode([
            'ambiente' => 'dev',
            'ruc' => $this->company->ruc,
            'periodo' => '2026-09',
            'tipo' => '01',
            'archivo' => basename($path->textReport(SriDocumentType::FiscalDocument, SriSyncFlow::Issued, SriIssuedStatus::Authorized)),
            'total' => 1,
            'clavesAcceso' => [str_repeat('1', 49)],
        ], JSON_THROW_ON_ERROR),
    );

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()
            ->where('s3_key', $path->accessKeys(SriDocumentType::FiscalDocument, SriSyncFlow::Issued, SriIssuedStatus::Authorized))
            ->firstOrFail()
            ->status)->toBe(SriSyncRunFileStatus::Invalid);
});

it('marca inválido el JSON de claves que no se puede decodificar', function (): void {
    $run = ReconcileFixtures::run($this->company);
    ReconcileFixtures::putPeriod($this->company, '2026-09');

    $path = ReconcileFixtures::path($this->company, '2026-09');
    Storage::disk('sri')->put($path->accessKeys(SriDocumentType::FiscalDocument), '{roto');

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->where('s3_key', $path->accessKeys(SriDocumentType::FiscalDocument))->firstOrFail()->error_message)
        ->toContain('JSON válido');
});

it('marca inválido el JSON de claves que no es un objeto', function (): void {
    $run = ReconcileFixtures::run($this->company);
    ReconcileFixtures::putPeriod($this->company, '2026-09');

    $path = ReconcileFixtures::path($this->company, '2026-09');
    Storage::disk('sri')->put($path->accessKeys(SriDocumentType::FiscalDocument), '"solo-texto"');

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->where('s3_key', $path->accessKeys(SriDocumentType::FiscalDocument))->firstOrFail()->error_message)
        ->toContain('objeto JSON');
});

it('propaga el event_id y generadoEn del manifiesto al run', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $run->callback_event_id = 'evt-match';
    $run->save();

    $manifest = reconcileBranchManifest($this->company, $run, '2026-09', ['event_id' => 'evt-match']);
    unset($manifest['ejecucion']['run_id']);
    $manifest['generadoEn'] = now()->toIso8601String();

    ReconcileFixtures::putPeriod($this->company, '2026-09');
    reconcileBranchPut($this->company, '2026-09', $manifest);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($result->manifest_event_id)->toBe('evt-match')
        ->and($result->manifest_generated_at)->not->toBeNull();
});

it('tolera un generadoEn inválido sin romper la reconciliación', function (): void {
    $run = ReconcileFixtures::run($this->company);

    $manifest = reconcileBranchManifest($this->company, $run, '2026-09');
    $manifest['generadoEn'] = 'no-es-una-fecha';

    ReconcileFixtures::putPeriod($this->company, '2026-09');
    reconcileBranchPut($this->company, '2026-09', $manifest);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($result->manifest_generated_at)->toBeNull();
});
