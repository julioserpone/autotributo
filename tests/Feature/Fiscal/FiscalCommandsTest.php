<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\FiscalFinding;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Sri\Contracts\SriXmlRecovery;
use App\Domain\Sri\Data\SriXmlLocation;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sri\ReconcileFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['tenancy.default_slug' => 'commands']);

    $this->tenant = Tenant::factory()->create(['slug' => 'commands']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018001',
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('detecta riesgos fiscales de todas las empresas del tenant activo', function (): void {
    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'totals_mismatch' => true,
        'issuer_ruc' => '1758871873001',
    ]);

    $this->artisan('fiscal:detect-risks', ['--period' => '2026-09'])
        ->expectsOutputToContain($this->company->legal_name)
        ->assertExitCode(0);

    expect(FiscalFinding::query()->count())->toBeGreaterThanOrEqual(1);
});

it('detecta riesgos solo para la empresa indicada', function (): void {
    $this->artisan('fiscal:detect-risks', ['company' => $this->company->public_id])
        ->assertExitCode(0);

    $this->artisan('fiscal:detect-risks', ['company' => 'no-existe'])
        ->expectsOutputToContain('No se encontraron empresas')
        ->assertExitCode(0);
});

it('inicializa el contexto por defecto cuando el comando corre sin tenant', function (): void {
    app(TenantContext::class)->end();

    $this->artisan('fiscal:detect-risks')->assertExitCode(0);
});

it('importa un manifiesto manual del robot y verifica el período con --no-import', function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    $key = str_repeat('1', 49);
    publishRobotPeriod($key, $this->company);

    $this->artisan('sri:import-manual', [
        'company' => $this->company->public_id,
        'period' => '2026-09',
        '--no-import' => true,
    ])
        ->expectsOutputToContain('parsing')
        ->assertExitCode(0);

    expect(SriSyncRun::query()->where('company_id', $this->company->id)->count())->toBe(1);
});

it('rechaza períodos con formato inválido y empresas inexistentes', function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    $this->artisan('sri:import-manual', [
        'company' => '999999',
        'period' => '2026-09',
    ])
        ->expectsOutputToContain('no existe')
        ->assertExitCode(1);

    $this->artisan('sri:import-manual', [
        'company' => (string) $this->company->id,
        'period' => '2026-13',
    ])
        ->expectsOutputToContain('AAAA-MM')
        ->assertExitCode(1);
});

it('informa cuando el robot todavía no terminó de publicar el periódico', function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    $this->artisan('sri:import-manual', [
        'company' => $this->company->public_id,
        'period' => '2026-09',
    ])
        ->expectsOutputToContain('todavía no está completo')
        ->assertExitCode(1);
});

it('reporta un fallo controlado cuando la recuperación lanza una excepción', function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    // La verificación del período en S3 falla de forma no controlada: el
    // comando debe capturar la excepción y reportar un fallo limpio.
    $this->app->instance(SriXmlRecovery::class, new class implements SriXmlRecovery
    {
        public function discover(SriSyncRun $run): bool
        {
            throw new RuntimeException('S3 caído');
        }

        public function find(SriSyncRun $run, SriSyncRunFile $file): ?SriXmlLocation
        {
            return null;
        }

        public function contents(SriXmlLocation $location): string
        {
            throw new RuntimeException('S3 caído');
        }

        /** @param array<string, int> $totals */
        public function mark(SriSyncRun $run, SriSyncRunFile $file, ?SriXmlLocation $location, array $totals): void {}
    });

    $this->artisan('sri:import-manual', [
        'company' => $this->company->public_id,
        'period' => '2026-09',
    ])
        ->expectsOutput('No fue posible importar el manifiesto manual del robot SRI.')
        ->assertExitCode(1);
});

/**
 * Publica en el disco falso un período que el robot deja listo para parsear.
 */
function publishRobotPeriod(string $key, Company $company): void
{
    // Se reutiliza la fixture del contrato del robot (manifest + TXT + claves +
    // XML por fila), que es la que deja el período completo y listo para parsear.
    ReconcileFixtures::putPeriod($company, '2026-09', SriDocumentType::FiscalDocument, $key."\n", [$key]);

    $template = (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml');
    ReconcileFixtures::putXml($company, '2026-09', $key, str_replace('{{CLAVE}}', $key, $template));
}
