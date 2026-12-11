<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Actions\ParseSriIssuedRun;
use App\Domain\Sri\Actions\ParseSriRun;
use App\Domain\Sri\Actions\RecoverSriRunFromS3;
use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Sri\Parsers\PeriodBatchBuilder;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Sri\AccessKeyFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('sri');
    config(['sri.robot.environment' => 'dev']);

    $this->tenant = Tenant::factory()->create(['slug' => 'parse-branches']);
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1758871873001',
    ]);

    $this->path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
});

afterEach(function (): void {
    $this->context->end();
});

function parseBranchRun(Company $tenantCompany, array $overrides = []): SriSyncRun
{
    return SriSyncRun::query()->create([
        'company_id' => $tenantCompany->id,
        'status' => SriSyncRunStatus::Parsing,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'flow' => SriSyncFlow::Received,
        'idempotency_key' => 'parse-'.uniqid(),
        'totals' => [],
        ...$overrides,
    ]);
}

function parseBranchFile(SriSyncRun $run, string $s3Key, SriDocumentType $type, SriSyncRunFileStatus $status = SriSyncRunFileStatus::Available): SriSyncRunFile
{
    return SriSyncRunFile::query()->create([
        'run_id' => $run->id,
        'file_name' => basename($s3Key),
        's3_key' => $s3Key,
        'document_type' => $type->value,
        'status' => $status,
    ]);
}

it('devuelve vacío un run de emitidos que no está en parsing', function (): void {
    $run = parseBranchRun($this->company, [
        'flow' => SriSyncFlow::Issued,
        'status' => SriSyncRunStatus::Downloading,
    ]);

    $result = app(ParseSriRun::class)->handle($run);

    expect($result['batches'])->toBe([])
        ->and($result['issued_batches'])->toBe([])
        ->and($result['run']->status)->not->toBe(SriSyncRunStatus::Parsing);
});

it('marca inválido un TXT del que no se puede deducir el período', function (): void {
    $run = parseBranchRun($this->company);
    parseBranchFile($run, 'dev/1758871873001/2026-09/archivo-sin-patron.txt', SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);
    $file = $result['run']->files()->where('s3_key', 'like', '%sin-patron%')->firstOrFail();

    expect($result['run']->status)->toBe(SriSyncRunStatus::Failed)
        ->and($file->status)->toBe(SriSyncRunFileStatus::Invalid);
});

it('marca inválido un TXT de un tipo no solicitado en el run', function (): void {
    $run = parseBranchRun($this->company, ['document_types' => ['04']]);
    $key = $this->path->textReport(SriDocumentType::FiscalDocument);
    parseBranchFile($run, $key, SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);
    $file = $result['run']->files()->where('s3_key', $key)->firstOrFail();

    expect($file->status)->toBe(SriSyncRunFileStatus::Invalid)
        ->and($file->error_message)->toContain('no fue solicitado');
});

it('marca faltante un TXT que ya no existe en S3', function (): void {
    $run = parseBranchRun($this->company);
    $key = $this->path->textReport(SriDocumentType::FiscalDocument);
    parseBranchFile($run, $key, SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);
    $file = $result['run']->files()->where('s3_key', $key)->firstOrFail();

    expect($file->status)->toBe(SriSyncRunFileStatus::Missing);
});

it('tolera un fallo inesperado del almacén de objetos', function (): void {
    $run = parseBranchRun($this->company);
    $key = $this->path->textReport(SriDocumentType::FiscalDocument);
    parseBranchFile($run, $key, SriDocumentType::FiscalDocument);

    $store = new class implements SriRobotObjectStore
    {
        public function exists(string $key): bool
        {
            return true;
        }

        public function read(string $key): string
        {
            throw new RuntimeException('disco caído');
        }

        public function sha256(string $key): string
        {
            return '';
        }

        public function keys(string $prefix): array
        {
            return [];
        }
    };

    $action = new ParseSriRun(
        $store,
        app(PeriodBatchBuilder::class),
        'dev',
        (new ReflectionClass(RecoverSriRunFromS3::class))->newInstanceWithoutConstructor(),
        (new ReflectionClass(ParseSriIssuedRun::class))->newInstanceWithoutConstructor(),
    );

    $result = $action->handle($run);

    expect($result['run']->status)->toBe(SriSyncRunStatus::Failed)
        ->and($result['run']->error_code)->toBe('no_access_keys');
});

it('interpreta el TXT sin JSON de claves declarado', function (): void {
    $run = parseBranchRun($this->company, ['periods' => [], 'date_from' => '2026-09-01', 'date_to' => '2026-09-30']);
    $key = AccessKeyFactory::make();
    Storage::disk('sri')->put($this->path->textReport(SriDocumentType::FiscalDocument), $key."\n");
    parseBranchFile($run, $this->path->textReport(SriDocumentType::FiscalDocument), SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);

    expect($result['batches'])->toHaveCount(1);
});

it('ignora un JSON de claves ilegible y uno que no es un objeto', function (): void {
    foreach (['{roto', '"solo-texto"'] as $index => $contents) {
        $run = parseBranchRun($this->company, ['periods' => []])->refresh();
        Storage::disk('sri')->put($this->path->textReport(SriDocumentType::FiscalDocument), AccessKeyFactory::make()."\n");
        parseBranchFile($run, $this->path->textReport(SriDocumentType::FiscalDocument), SriDocumentType::FiscalDocument);
        Storage::disk('sri')->put($this->path->accessKeys(SriDocumentType::FiscalDocument), $contents);
        parseBranchFile($run, $this->path->accessKeys(SriDocumentType::FiscalDocument), SriDocumentType::FiscalDocument);

        $result = app(ParseSriRun::class)->handle($run);

        expect($result['batches'])->toHaveCount(1);
    }
});

it('interpreta los XML cuando no hay un TXT válido', function (): void {
    $run = parseBranchRun($this->company);
    $key = AccessKeyFactory::make();

    Storage::disk('sri')->put($this->path->xml(SriDocumentType::FiscalDocument, $key), '<factura/>');
    parseBranchFile($run, $this->path->xml(SriDocumentType::FiscalDocument, $key), SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);

    expect($result['batches'])->toHaveCount(1)
        ->and($result['batches'][0]->count())->toBe(1)
        ->and($result['run']->totals['found'])->toBe(1);
});

it('ignora los XML con clave inválida o de otro tipo y período', function (): void {
    $run = parseBranchRun($this->company);
    $directory = $this->path->xmlDirectory(SriDocumentType::FiscalDocument);

    parseBranchFile($run, $directory.'/no-es-clave.xml', SriDocumentType::FiscalDocument);
    $wrongType = AccessKeyFactory::make(type: SriDocumentType::CreditNote->value);
    parseBranchFile($run, $directory.'/'.$wrongType.'.xml', SriDocumentType::FiscalDocument);
    $wrongPeriod = AccessKeyFactory::make(date: '15082026');
    parseBranchFile($run, $directory.'/'.$wrongPeriod.'.xml', SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);

    expect($result['batches'])->toBe([])
        ->and($result['run']->status)->toBe(SriSyncRunStatus::Failed);
});

it('no duplica un XML cuando el TXT del mismo tipo ya produjo lote', function (): void {
    $run = parseBranchRun($this->company);
    $key = AccessKeyFactory::make();

    Storage::disk('sri')->put($this->path->textReport(SriDocumentType::FiscalDocument), $key."\n");
    parseBranchFile($run, $this->path->textReport(SriDocumentType::FiscalDocument), SriDocumentType::FiscalDocument);

    Storage::disk('sri')->put($this->path->xml(SriDocumentType::FiscalDocument, $key), '<factura/>');
    parseBranchFile($run, $this->path->xml(SriDocumentType::FiscalDocument, $key), SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);

    expect($result['batches'])->toHaveCount(1);
});

it('tolera un manifiesto ilegible al buscar tipos declarados', function (): void {
    $run = parseBranchRun($this->company);
    $key = AccessKeyFactory::make();

    Storage::disk('sri')->put($this->path->textReport(SriDocumentType::FiscalDocument), $key."\n");
    Storage::disk('sri')->put($this->path->manifest(), '{invalido');
    parseBranchFile($run, $this->path->textReport(SriDocumentType::FiscalDocument), SriDocumentType::FiscalDocument);

    $result = app(ParseSriRun::class)->handle($run);

    expect($result['batches'])->toHaveCount(1);
});
