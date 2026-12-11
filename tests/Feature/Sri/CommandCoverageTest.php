<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sri\AccessKeyFactory;
use Tests\Support\Sri\ReconcileFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('sri');
    config([
        'tenancy.default_slug' => 'command-coverage',
        'sri.robot.environment' => 'dev',
    ]);

    $this->tenant = Tenant::factory()->create(['slug' => 'command-coverage']);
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

function commandCoverageRun(Company $company, array $overrides = []): SriSyncRun
{
    return SriSyncRun::create([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'status' => SriSyncRunStatus::Failed,
        'date_from' => '2026-11-01',
        'date_to' => '2026-11-30',
        'periods' => ['2026-11'],
        'document_types' => ['01'],
        'idempotency_key' => 'command-coverage-'.bin2hex(random_bytes(6)),
        'totals' => ['found' => 1, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 1],
        ...$overrides,
    ]);
}

it('importa un manifiesto manual completo e informa el reporte', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000001');

    ReconcileFixtures::putPeriod(
        $this->company,
        '2026-09',
        SriDocumentType::FiscalDocument,
        $key."\n",
        [$key],
    );

    $template = (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml');
    ReconcileFixtures::putXml($this->company, '2026-09', $key, str_replace('{{CLAVE}}', $key, $template));

    // Sin contexto activo: el comando debe inicializar el tenant por defecto.
    $this->context->end();

    $this->artisan('sri:import-manual', [
        'company' => $this->company->public_id,
        'period' => '2026-09',
    ])
        ->expectsOutputToContain('encontrados=1')
        ->assertSuccessful();

    expect(FiscalDocument::query()->count())->toBe(1);
});

it('resuelve el run emitido por id numérico y reporta una recuperación que ya terminó', function (): void {
    $source = commandCoverageRun($this->company, [
        'flow' => App\Domain\Sri\Enums\SriSyncFlow::Issued,
        'error_code' => 'import_failed',
    ]);

    commandCoverageRun($this->company, [
        'status' => SriSyncRunStatus::Completed,
        'flow' => App\Domain\Sri\Enums\SriSyncFlow::Issued,
        'idempotency_key' => 'retry-issued-import-'.$source->id,
    ]);

    $this->artisan('sri:retry-issued-import', ['run' => (string) $source->id])
        ->expectsOutputToContain('ya terminó con estado completed')
        ->assertSuccessful();
});

it('informa cuando la recuperación previa también falló', function (): void {
    $source = commandCoverageRun($this->company, [
        'flow' => App\Domain\Sri\Enums\SriSyncFlow::Issued,
        'error_code' => 'import_failed',
    ]);

    commandCoverageRun($this->company, [
        'status' => SriSyncRunStatus::Failed,
        'flow' => App\Domain\Sri\Enums\SriSyncFlow::Issued,
        'idempotency_key' => 'retry-issued-import-'.$source->id,
    ]);

    $this->artisan('sri:retry-issued-import', ['run' => (string) $source->id])
        ->expectsOutputToContain('también falló')
        ->assertFailed();
});

it('reporta el fallo al preparar la reimportación cuando faltan artefactos', function (): void {
    $source = commandCoverageRun($this->company, [
        'flow' => App\Domain\Sri\Enums\SriSyncFlow::Issued,
        'error_code' => 'import_failed',
    ]);

    $this->artisan('sri:retry-issued-import', ['run' => $source->public_id])
        ->expectsOutputToContain('No fue posible preparar la reimportación')
        ->assertFailed();
});

it('reconcilia runs activos y reporta cuántos procesó', function (): void {
    commandCoverageRun($this->company, [
        'status' => SriSyncRunStatus::Invoking,
        'error_code' => null,
    ]);

    $this->artisan('sri:reconcile-runs')
        ->expectsOutputToContain('Runs reconciliados: 1')
        ->assertSuccessful();
});

it('captura el fallo del contexto al reconciliar runs', function (): void {
    config(['tenancy.default_slug' => 'no-existe']);
    $this->context->end();

    $this->artisan('sri:reconcile-runs')
        ->expectsOutput('No fue posible reconciliar los runs del robot SRI.')
        ->assertFailed();
});

it('captura el fallo del contexto al interpretar y al importar un run', function (): void {
    config(['tenancy.default_slug' => 'no-existe']);
    $this->context->end();

    $this->artisan('sri:parse-run', ['run' => '1'])
        ->expectsOutput('No fue posible interpretar el run del robot SRI.')
        ->assertFailed();

    $this->artisan('sri:import-run', ['run' => '1'])
        ->expectsOutput('No fue posible importar el run del robot SRI.')
        ->assertFailed();
});

it('importa un run recibido ya publicado en S3 desde el comando', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000002');

    ReconcileFixtures::putPeriod(
        $this->company,
        '2026-09',
        SriDocumentType::FiscalDocument,
        $key."\n",
        [$key],
    );

    $template = (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml');
    ReconcileFixtures::putXml($this->company, '2026-09', $key, str_replace('{{CLAVE}}', $key, $template));

    $run = ReconcileFixtures::run($this->company);

    $this->artisan('sri:import-run', ['run' => $run->public_id])
        ->expectsOutputToContain('encontrados=1')
        ->assertSuccessful();

    expect(FiscalDocument::query()->count())->toBe(1);
});

it('cierra sin pendientes un run ya completado al recuperarlo', function (): void {
    $run = commandCoverageRun($this->company, [
        'status' => SriSyncRunStatus::Completed,
        'error_code' => null,
    ]);

    $this->artisan('sri:recover-run', ['run' => (string) $run->id])
        ->expectsOutputToContain('quedó cerrado sin pendientes')
        ->assertSuccessful();
});

it('muestra la tabla de métricas sin --json y cuenta los estados activos', function (): void {
    commandCoverageRun($this->company, ['status' => SriSyncRunStatus::Partial, 'error_code' => 'partial_import']);
    commandCoverageRun($this->company, ['status' => SriSyncRunStatus::Parsing, 'error_code' => null]);

    $this->artisan('sri:metrics')
        ->expectsOutputToContain('Runs totales')
        ->expectsOutputToContain('Parciales')
        ->assertSuccessful();
});

it('captura el fallo de base de datos al calcular métricas', function (): void {
    DB::listen(static function ($query): void {
        if (str_contains($query->sql, 'sri_sync_runs')) {
            throw new RuntimeException('fallo simulado de base de datos');
        }
    });

    $this->artisan('sri:metrics')
        ->expectsOutput('No fue posible obtener las métricas del pipeline SRI.')
        ->assertFailed();
});
