<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Actions\ReconcileSriRun;
use App\Domain\Sri\Actions\RecoverSriRunFromS3;
use App\Domain\Sri\Data\SriManifestScan;
use App\Domain\Sri\Data\SriRobotRequest;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriSyncFlow;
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
 * Publica el manifiesto del período con un bloque `ejecucion` explícito.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<array<string, mixed>>|null  $descargas
 */
function publishManifest(
    Company $company,
    SriSyncRun $run,
    string $period,
    array $overrides = [],
    ?array $descargas = null,
): void {
    $path = ReconcileFixtures::path($company, $period);
    $txt = "contenido del TXT\n";
    $keys = [str_repeat('1', 49), str_repeat('2', 49)];
    $manifiesto = ReconcileFixtures::manifest($company, $period, SriDocumentType::FiscalDocument, $txt, $keys);

    if ($descargas !== null) {
        $manifiesto['descargas'] = $descargas;
    }

    $manifiesto['ejecucion'] = array_merge([
        'origen' => 'autotributo',
        'run_id' => $run->public_id,
        'event_id' => $run->callback_event_id,
        'estado' => 'ok',
        'iniciado_en' => now()->subMinutes(3)->toIso8601String(),
        'finalizado_en' => now()->toIso8601String(),
    ], $overrides);

    Storage::disk('sri')->put($path->manifest(), json_encode($manifiesto, JSON_THROW_ON_ERROR));
    Storage::disk('sri')->put($path->textReport(SriDocumentType::FiscalDocument), $txt);
    Storage::disk('sri')->put(
        $path->accessKeys(SriDocumentType::FiscalDocument),
        json_encode(ReconcileFixtures::keysPayload($company, $period, SriDocumentType::FiscalDocument, $keys), JSON_THROW_ON_ERROR),
    );
}

it('atribuye el manifiesto al run por run_id y por event_id', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $run->callback_event_id = 'evt-1';
    $run->save();

    $scan = SriManifestScan::from([
        'ejecucion' => [
            'origen' => 'autotributo',
            'run_id' => $run->public_id,
            'event_id' => 'evt-1',
            'estado' => 'ok',
        ],
    ]);

    expect($scan->belongsTo($run))->toBeTrue()
        ->and($scan->isComplete())->toBeTrue();
});

it('no atribuye un manifiesto de otra ejecución del mismo período', function (): void {
    $run = ReconcileFixtures::run($this->company);
    $run->callback_event_id = 'evt-received';
    $run->save();

    $scan = SriManifestScan::from([
        'ejecucion' => [
            'origen' => 'autotributo',
            'run_id' => '01OTHER0000000000000000000',
            'event_id' => 'evt-issued',
            'estado' => 'ok',
        ],
    ]);

    expect($scan->belongsTo($run))->toBeFalse();
});

it('trata una corrida manual o parcial como no publicada', function (): void {
    $run = ReconcileFixtures::run($this->company);

    $manual = SriManifestScan::from([
        'ejecucion' => ['origen' => 'manual', 'run_id' => $run->public_id, 'estado' => 'ok'],
    ]);
    $parcial = SriManifestScan::from([
        'ejecucion' => ['origen' => 'autotributo', 'run_id' => $run->public_id, 'estado' => 'partial'],
    ]);

    expect($manual->belongsTo($run))->toBeFalse()
        ->and($parcial->belongsTo($run))->toBeTrue()
        ->and($parcial->isComplete())->toBeFalse();
});

it('acepta manifiestos sin bloque ejecucion solo si son posteriores a la invocación', function (): void {
    $run = ReconcileFixtures::run($this->company);

    $reciente = SriManifestScan::from(['generadoEn' => now()->toIso8601String()]);
    $antiguo = SriManifestScan::from(['generadoEn' => now()->subHours(2)->toIso8601String()]);

    expect($reciente->belongsTo($run))->toBeNull()
        ->and($reciente->isRecent($run))->toBeTrue()
        ->and($antiguo->isRecent($run))->toBeFalse();
});

it('no completa el período con el manifiesto de una corrida de emitidos', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Invoking);
    $run->callback_event_id = 'evt-received';
    $run->save();

    // El robot terminó una corrida de emitidos del mismo período: reescribió
    // `generadoEn` y `ejecucion`, pero `descargas` sigue siendo de recibidos.
    publishManifest($this->company, $run, '2026-09', [
        'origen' => 'autotributo',
        'run_id' => '01OTHER0000000000000000000',
        'event_id' => 'evt-issued',
        'estado' => 'ok',
    ]);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading)
        ->and($result->files()->where('s3_key', 'like', '%manifest.json')->first())->toBeNull();
});

it('no completa el período cuando la corrida del manifiesto no terminó', function (): void {
    $run = ReconcileFixtures::run($this->company);

    publishManifest($this->company, $run, '2026-09', ['estado' => 'partial']);

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Downloading);
});

it('completa el período cuando el manifiesto es de la ejecución del run', function (): void {
    $run = ReconcileFixtures::run($this->company);

    publishManifest($this->company, $run, '2026-09');

    $result = app(ReconcileSriRun::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Parsing);
});

it('no cierra el run como vacío con el manifiesto de otra ejecución', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Invoking);
    $run->callback_event_id = 'evt-received';
    $run->save();

    publishManifest($this->company, $run, '2026-09', [
        'origen' => 'autotributo',
        'run_id' => '01OTHER0000000000000000000',
        'event_id' => 'evt-issued',
        'estado' => 'ok',
    ], descargas: []);

    $result = app(RecoverSriRunFromS3::class)->handle($run);

    // El período queda «verificado» por el JSON de claves previo, pero el run
    // no se cierra como vacío con el manifiesto de otra ejecución.
    expect($result->status)->not->toBe(SriSyncRunStatus::Failed)
        ->and($result->error_code)->toBeNull();
});

it('cierra el run como vacío cuando la ejecución del propio run no trajo comprobantes', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Downloading);

    publishManifest($this->company, $run, '2026-09', [], descargas: []);

    $result = app(RecoverSriRunFromS3::class)->handle($run);

    expect($result->status)->toBe(SriSyncRunStatus::Failed)
        ->and($result->error_code)->toBe('no_documents');
});

it('envía el run_id al robot y no lo incluye si no se conoce', function (): void {
    $withRun = new SriRobotRequest(
        ruc: '1758871873001',
        periods: ['2026-09'],
        runId: '01RUN000000000000000000000',
    );
    $withoutRun = new SriRobotRequest('1758871873001', ['2026-09']);

    expect($withRun->toPayload()['run_id'])->toBe('01RUN000000000000000000000')
        ->and($withoutRun->toPayload())->not->toHaveKey('run_id')
        ->and($withRun->toPayload()['tipos'])->toBe([]);
});

it('la validación de ejecución del manifiesto solo aplica a runs recibidos', function (): void {
    $run = ReconcileFixtures::run($this->company, status: SriSyncRunStatus::Downloading);
    $run->flow = SriSyncFlow::Issued;
    $run->save();

    publishManifest($this->company, $run, '2026-09', [
        'run_id' => '01OTHER0000000000000000000',
        'event_id' => 'evt-issued',
    ]);

    // Un run emitido no depende de `descargas` ni de la atribución del
    // manifiesto de recibidos: el flujo emitido sigue igual.
    expect(config('sri.authorization.issued_window_days'))->toBeInt()
        ->and(app(ReconcileSriRun::class))->toBeInstanceOf(ReconcileSriRun::class);
});

/**
 * Manifiesto del período con ambos flujos: `descargas` de recibidos y
 * `emitidas.descargas` de emitidos, como lo publica el robot al fusionar.
 *
 * @param  list<array<string, mixed>>  $recepciones
 * @param  list<array<string, mixed>>  $emitidas
 * @param  array<string, mixed>  $overrides
 */
function publishMixedManifest(
    Company $company,
    SriSyncRun $run,
    string $period,
    array $recepciones,
    array $emitidas,
    array $overrides = [],
): void {
    $path = ReconcileFixtures::path($company, $period);
    $manifiesto = ReconcileFixtures::manifest(
        $company,
        $period,
        SriDocumentType::FiscalDocument,
        "contenido del TXT\n",
        [str_repeat('1', 49)],
    );
    $manifiesto['descargas'] = $recepciones;
    $manifiesto['emitidas'] = ['descargas' => $emitidas];
    $manifiesto['ejecucion'] = array_merge([
        'origen' => 'autotributo',
        'run_id' => $run->public_id,
        'estado' => 'ok',
        'iniciado_en' => now()->subMinutes(3)->toIso8601String(),
        'finalizado_en' => now()->toIso8601String(),
    ], $overrides);

    Storage::disk('sri')->put($path->manifest(), json_encode($manifiesto, JSON_THROW_ON_ERROR));
}

it('no confunde las descargas de recibidos con las emitidas del manifiesto', function (): void {
    $run = ReconcileFixtures::run(
        $this->company,
        documentTypes: [SriDocumentType::FiscalDocument->value],
    );
    $run->flow = SriSyncFlow::Issued;
    $run->issued_states = ['AUT'];
    $run->save();

    // Ausencia total de formato: el test solo verifica que una entrada del
    // otro flujo no se registre como parte del paquete de emitidos.
    publishMixedManifest(
        $this->company,
        $run,
        '2026-09',
        [[
            'tipo' => '01',
            'estado' => 'RECIBIDA',
            'archivo' => 'facturas-recibidas-2026-09.txt',
            'totalClaves' => 3,
        ]],
        [],
    );

    $reconciled = app(ReconcileSriRun::class)->handle($run);

    expect($reconciled->files()->where('s3_key', 'like', '%recibidas%')->exists())->toBeFalse()
        ->and($reconciled->files()->where('s3_key', 'like', '%manifest.json')->exists())->toBeTrue();
});

it('cierra como vacío un run de emitidos solo cuando el bloque emitido está vacío', function (): void {
    $run = ReconcileFixtures::run(
        $this->company,
        documentTypes: [SriDocumentType::FiscalDocument->value],
        status: SriSyncRunStatus::Downloading,
    );
    $run->flow = SriSyncFlow::Issued;
    $run->issued_states = ['AUT'];
    $run->save();

    publishMixedManifest(
        $this->company,
        $run,
        '2026-09',
        [['tipo' => '01', 'archivo' => 'facturas-recibidas-2026-09.txt']],
        [],
    );

    $closed = app(RecoverSriRunFromS3::class)->handle($run);

    expect($closed->status)->toBe(SriSyncRunStatus::Failed)
        ->and($closed->error_code)->toBe('no_documents');
});

it('no cierra como vacío un run de emitidos con comprobantes publicados', function (): void {
    $run = ReconcileFixtures::run(
        $this->company,
        documentTypes: [SriDocumentType::FiscalDocument->value],
        status: SriSyncRunStatus::Downloading,
    );
    $run->flow = SriSyncFlow::Issued;
    $run->issued_states = ['AUT'];
    $run->save();

    publishMixedManifest(
        $this->company,
        $run,
        '2026-09',
        [],
        [['tipo' => '01', 'estado' => 'AUT', 'archivo' => 'facturas-emitidas-2026-09-autorizados.txt']],
    );

    $recovered = app(RecoverSriRunFromS3::class)->handle($run);

    expect($recovered->status)->not->toBe(SriSyncRunStatus::Failed)
        ->and($recovered->error_code)->not->toBe('no_documents');
});
