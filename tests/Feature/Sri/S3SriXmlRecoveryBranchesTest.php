<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Actions\S3SriXmlRecovery;
use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Data\SriXmlLocation;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Exceptions\SriRobotObjectNotFound;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Sri\AccessKeyFactory;

uses(RefreshDatabase::class);

final class RecordingRobotStore implements SriRobotObjectStore
{
    /** @var array<string, string> */
    public array $objects = [];

    /** @var array<string, Throwable> */
    public array $readFailures = [];

    public bool $listFails = false;

    /** @var array<string, list<string>> */
    public array $listed = [];

    public function exists(string $key): bool
    {
        return array_key_exists($key, $this->objects) || array_key_exists($key, $this->readFailures);
    }

    public function read(string $key): string
    {
        if (isset($this->readFailures[$key])) {
            throw $this->readFailures[$key];
        }

        if (! array_key_exists($key, $this->objects)) {
            throw SriRobotObjectNotFound::forKey($key);
        }

        return $this->objects[$key];
    }

    public function sha256(string $key): string
    {
        return hash('sha256', $this->read($key));
    }

    public function keys(string $prefix): array
    {
        if ($this->listFails) {
            throw new RuntimeException('listado no disponible');
        }

        return $this->listed[$prefix] ?? [];
    }
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 's3-xml-recovery']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1758871873001',
    ]);

    $this->store = new RecordingRobotStore;
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

function s3Recovery(RecordingRobotStore $store): S3SriXmlRecovery
{
    return new S3SriXmlRecovery($store, 'dev');
}

function s3RecoveryRun(Company $company, array $overrides = []): SriSyncRun
{
    return SriSyncRun::create([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'status' => SriSyncRunStatus::Invoking,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 's3-recovery-'.bin2hex(random_bytes(6)),
        'totals' => [],
        ...$overrides,
    ]);
}

function s3RecoveryPath(Company $company, string $period = '2026-09'): SriRobotObjectPath
{
    return new SriRobotObjectPath('dev', $company->ruc, $period);
}

it('ignora manifiestos emitidos ilegibles o con error de lectura', function (): void {
    $run = s3RecoveryRun($this->company, [
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09', '2026-10'],
    ]);

    $september = s3RecoveryPath($this->company, '2026-09');
    $october = s3RecoveryPath($this->company, '2026-10');

    $this->store->objects[$september->manifest()] = '{no-json';
    $this->store->readFailures[$october->manifest()] = new RuntimeException('S3 caído');

    expect(s3Recovery($this->store)->discover($run))->toBeFalse();
});

it('expone las claves declaradas del lote para todos los tipos y períodos', function (): void {
    $first = AccessKeyFactory::make(sequential: '000000001');
    $second = AccessKeyFactory::make(sequential: '000000002');
    $path = s3RecoveryPath($this->company);

    $this->store->objects[$path->accessKeys(SriDocumentType::FiscalDocument)] = (string) json_encode([
        'clavesAcceso' => [$first, $second],
    ]);

    $run = s3RecoveryRun($this->company);

    expect(s3Recovery($this->store)->accessKeys($run))->toBe([
        $first => ['01', '2026-09'],
        $second => ['01', '2026-09'],
    ]);
});

it('deriva los períodos del rango de fechas cuando el run no los trae', function (): void {
    $august = AccessKeyFactory::make(date: '15082026', sequential: '000000003');
    $september = AccessKeyFactory::make(date: '15092026', sequential: '000000004');

    foreach (['2026-08' => $august, '2026-09' => $september] as $period => $key) {
        $path = s3RecoveryPath($this->company, $period);
        $this->store->objects[$path->accessKeys(SriDocumentType::FiscalDocument)] = (string) json_encode([
            'clavesAcceso' => [$key],
        ]);
    }

    $run = s3RecoveryRun($this->company, [
        'periods' => [],
        'date_from' => '2026-08-01',
        'date_to' => '2026-09-30',
    ]);

    expect(s3Recovery($this->store)->accessKeys($run))->toHaveCount(2);
});

it('devuelve null al ubicar XML sin tipo o de un período ajeno', function (): void {
    $recovery = s3Recovery($this->store);
    $run = s3RecoveryRun($this->company);
    $key = AccessKeyFactory::make();

    $sinTipo = new SriSyncRunFile(['s3_key' => 'dev/1758871873001/2026-09/facturas-recibidas-2026-09-xml/'.$key.'.xml']);
    expect($recovery->find($run, $sinTipo))->toBeNull();

    $sinClave = new SriSyncRunFile(['document_type' => SriDocumentType::FiscalDocument]);
    expect($recovery->find($run, $sinClave))->toBeNull();

    $otroPeriodo = new SriSyncRunFile([
        's3_key' => 'dev/1758871873001/2026-08/facturas-recibidas-2026-08-xml/'.$key.'.xml',
        'document_type' => SriDocumentType::FiscalDocument,
    ]);
    expect($recovery->find($run, $otroPeriodo))->toBeNull();
});

it('devuelve null cuando el XML está vacío o supera el tamaño máximo', function (): void {
    $recovery = s3Recovery($this->store);
    $run = s3RecoveryRun($this->company);
    $key = AccessKeyFactory::make();
    $path = s3RecoveryPath($this->company);

    $this->store->objects[$path->accessKeys(SriDocumentType::FiscalDocument)] = (string) json_encode([
        'clavesAcceso' => [$key],
    ]);
    $this->store->objects[$path->xml(SriDocumentType::FiscalDocument, $key)] = '';

    $file = new SriSyncRunFile([
        's3_key' => $path->xml(SriDocumentType::FiscalDocument, $key),
        'document_type' => SriDocumentType::FiscalDocument,
    ]);

    expect($recovery->find($run, $file))->toBeNull();
});

it('desenvuelve el comprobante interior de la respuesta de autorización', function (): void {
    $recovery = s3Recovery($this->store);
    $key = AccessKeyFactory::make();
    $path = s3RecoveryPath($this->company);

    $envelope = '<autorizacion><comprobante><![CDATA[<factura>ok</factura>]]></comprobante></autorizacion>';
    $this->store->objects['xml-envelope'] = $envelope;
    $location = new SriXmlLocation(SriDocumentType::FiscalDocument, '2026-09', 'xml-envelope', 'hash');

    expect($recovery->contents($location))->toBe('<factura>ok</factura>');

    $this->store->objects['xml-raw'] = '<root><comprobante';
    $rawLocation = new SriXmlLocation(SriDocumentType::FiscalDocument, '2026-09', 'xml-raw', 'hash');
    expect($recovery->contents($rawLocation))->toBe('<root><comprobante');

    $this->store->objects['xml-comentario'] = '<!-- <comprobante --><root>x</root>';
    $commentLocation = new SriXmlLocation(SriDocumentType::FiscalDocument, '2026-09', 'xml-comentario', 'hash');
    expect($recovery->contents($commentLocation))->toBe('<!-- <comprobante --><root>x</root>');

    $this->store->objects['xml-vacio'] = '<root><comprobante></comprobante></root>';
    $emptyLocation = new SriXmlLocation(SriDocumentType::FiscalDocument, '2026-09', 'xml-vacio', 'hash');
    expect($recovery->contents($emptyLocation))->toBe('<root><comprobante></comprobante></root>');

    $this->store->objects['xml-sin-comprobante'] = '<factura>directa</factura>';
    $plainLocation = new SriXmlLocation(SriDocumentType::FiscalDocument, '2026-09', 'xml-sin-comprobante', 'hash');
    expect($recovery->contents($plainLocation))->toBe('<factura>directa</factura>');
});

it('tolera fallos al listar las claves XML del bucket', function (): void {
    $run = s3RecoveryRun($this->company);
    $path = s3RecoveryPath($this->company);

    $this->store->objects[$path->accessKeys(SriDocumentType::FiscalDocument)] = (string) json_encode([
        'clavesAcceso' => [],
    ]);
    $this->store->listFails = true;

    expect(s3Recovery($this->store)->discover($run))->toBeTrue();
});

it('ignora manifiestos con JSON roto, lectura fallida o de otra empresa', function (): void {
    $run = s3RecoveryRun($this->company);
    $path = s3RecoveryPath($this->company);

    $this->store->objects[$path->manifest()] = '{roto';
    expect(s3Recovery($this->store)->discover($run))->toBeFalse();

    $this->store->objects[$path->manifest()] = '{"ambiente":"dev"}';
    $this->store->readFailures[$path->manifest()] = new RuntimeException('S3 caído');
    expect(s3Recovery($this->store)->discover($run))->toBeFalse();

    unset($this->store->readFailures[$path->manifest()]);
    $this->store->objects[$path->manifest()] = (string) json_encode([
        'ambiente' => 'dev',
        'ruc' => '0999999999001',
        'periodo' => '2026-09',
        'descargas' => [],
    ]);
    expect(s3Recovery($this->store)->discover($run))->toBeFalse();
});

it('acepta un manifiesto sin descargas y otro con la lista de claves no indexada', function (): void {
    $run = s3RecoveryRun($this->company);
    $path = s3RecoveryPath($this->company);

    $this->store->objects[$path->manifest()] = (string) json_encode([
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'descargas' => '01,07',
        'generadoEn' => now()->toIso8601String(),
    ]);
    expect(s3Recovery($this->store)->discover($run))->toBeTrue();

    $this->store->objects[$path->accessKeys(SriDocumentType::FiscalDocument)] = (string) json_encode([
        'clavesAcceso' => 'no-es-lista',
    ]);
    $this->store->objects[$path->manifest()] = (string) json_encode([
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'generadoEn' => now()->toIso8601String(),
    ]);
    expect(s3Recovery($this->store)->discover($run))->toBeTrue();
});

it('tolera índices de claves ilegibles al verificar el período', function (): void {
    $run = s3RecoveryRun($this->company);
    $path = s3RecoveryPath($this->company);

    $this->store->readFailures[$path->accessKeys(SriDocumentType::FiscalDocument)] = new RuntimeException('S3 caído');

    expect(s3Recovery($this->store)->discover($run))->toBeTrue();
});
