<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Sri\Actions\ImportSriIssuedRows;
use App\Domain\Sri\Actions\ImportSriRun;
use App\Domain\Sri\Actions\ParseSriRun;
use App\Domain\Sri\Actions\ReconcileSriRun;
use App\Domain\Sri\Contracts\SriAuthorizationGateway;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Data\AuthorizationResult;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Enums\AuthorizationStatus;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Sri\Parsers\SriIssuedReportParser;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Integrations\Sri\FakeSriAuthorizationGateway;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Sri\AccessKeyFactory;
use Tests\Support\Sri\RidePdfFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 12:00:00'));
    Storage::fake('sri');
    config([
        'sri.robot.environment' => 'dev',
        'sri.authorization.issued_window_days' => 15,
    ]);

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

it('interpreta importes que omiten el cero antes del decimal', function (
    string $subtotal,
    string $tax,
    string $total,
    int $expectedSubtotal,
    int $expectedTax,
    int $expectedTotal,
): void {
    $key = AccessKeyFactory::make(date: '15092026');
    $batch = app(SriIssuedReportParser::class)->parse(
        contents: issuedReportRow($key, $subtotal, $tax, $total),
        period: '2026-09',
        companyRuc: $this->company->ruc,
        type: SriDocumentType::FiscalDocument,
        status: SriIssuedStatus::Authorized,
        listedKeys: [$key],
    );
    $row = $batch->rows[0];

    expect($batch->isConsistent())->toBeTrue()
        ->and($row->subtotalCents)->toBe($expectedSubtotal)
        ->and($row->taxCents)->toBe($expectedTax)
        ->and($row->totalCents)->toBe($expectedTotal);
})->with([
    'positive subunit amounts' => ['.01', '.68', '5.2', 1, 68, 520],
    'negative subunit amounts' => ['-.01', '-.68', '-.2', -1, -68, -20],
]);

it('deriva el total de una nota de crédito cuando el TXT no lo incluye', function (
    string $subtotal,
    string $tax,
    int $expectedTotal,
): void {
    $key = AccessKeyFactory::make(
        date: '04112026',
        type: SriDocumentType::CreditNote->value,
        sequential: '000000013',
    );
    $report = implode("\t", [
        'COMPROBANTE',
        'SERIE_COMPROBANTE',
        'CLAVE_ACCESO',
        'FECHA_AUTORIZACION',
        'FECHA_EMISION',
        'VALOR_SIN_IMPUESTOS',
        'IVA',
    ])."\n".implode("\t", [
        'Nota de Crédito',
        '001-001-000000013',
        $key,
        '04/11/2026 18:03:56',
        '04/11/2026 00:00:00',
        $subtotal,
        $tax,
    ])."\n";

    $batch = app(SriIssuedReportParser::class)->parse(
        contents: $report,
        period: '2026-11',
        companyRuc: $this->company->ruc,
        type: SriDocumentType::CreditNote,
        status: SriIssuedStatus::Authorized,
        listedKeys: [$key],
    );

    expect($batch->isConsistent())->toBeTrue()
        ->and($batch->rows[0]->subtotalCents)->toBe((int) str_replace('.', '', $subtotal))
        ->and($batch->rows[0]->totalCents)->toBe($expectedTotal);
})->with([
    'amounts below one dollar' => ['.85', '.15', 100],
    'document example' => ['893.65', '134.05', 102_770],
]);

it('acepta comprobantes de retención sin importes en el TXT', function (): void {
    $key = AccessKeyFactory::make(
        date: '04112026',
        type: SriDocumentType::Withholding->value,
        sequential: '000000014',
    );
    $headers = [
        'COMPROBANTE',
        'SERIE_COMPROBANTE',
        'CLAVE_ACCESO',
        'FECHA_AUTORIZACION',
        'FECHA_EMISION',
    ];
    $values = [
        'Comprobante de Retención',
        '001-001-000000014',
        $key,
        '04/11/2026 18:03:56',
        '04/11/2026 00:00:00',
    ];
    $reports = [
        implode("\t", $headers)."\n".implode("\t", $values)."\n",
        implode("\t", [...$headers, 'VALOR_SIN_IMPUESTOS', 'IVA', 'IMPORTE_TOTAL'])."\n"
            .implode("\t", [...$values, '', '', ''])."\n",
    ];

    foreach ($reports as $report) {
        $batch = app(SriIssuedReportParser::class)->parse(
            contents: $report,
            period: '2026-11',
            companyRuc: $this->company->ruc,
            type: SriDocumentType::Withholding,
            status: SriIssuedStatus::Authorized,
            listedKeys: [$key],
        );

        expect($batch->isConsistent())->toBeTrue()
            ->and($batch->rows[0]->subtotalCents)->toBe(0)
            ->and($batch->rows[0]->taxCents)->toBe(0)
            ->and($batch->rows[0]->totalCents)->toBe(0);
    }
});

it('importa todos los estados emitidos y consulta el XML solo para autorizados recientes', function (): void {
    $type = SriDocumentType::FiscalDocument;
    $statuses = [
        SriIssuedStatus::Authorized,
        SriIssuedStatus::NotAuthorized,
        SriIssuedStatus::Processing,
    ];
    $keys = [
        AccessKeyFactory::make(date: '15092026', sequential: '000000123'),
        AccessKeyFactory::make(date: '15092026', sequential: '000000124'),
        AccessKeyFactory::make(date: '15092026', sequential: '000000125'),
    ];
    $path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
    $entries = [];

    foreach ($statuses as $index => $status) {
        $key = $keys[$index];
        $reportPath = $path->textReport($type, SriSyncFlow::Issued, $status);
        $keysPath = $path->accessKeys($type, SriSyncFlow::Issued, $status);
        $ridePath = $status === SriIssuedStatus::Authorized
            ? $path->ride($type, $status, $key)
            : null;
        $report = issuedReportRow($key);

        Storage::disk('sri')->put($reportPath, $report);
        Storage::disk('sri')->put($keysPath, json_encode([
            'flujo' => 'emitidos',
            'ambiente' => 'dev',
            'ruc' => $this->company->ruc,
            'periodo' => '2026-09',
            'tipo' => $type->value,
            'estado' => $status->value,
            'archivo' => basename($reportPath),
            'total' => 1,
            'clavesAcceso' => [$key],
        ], JSON_THROW_ON_ERROR));

        if ($ridePath !== null) {
            Storage::disk('sri')->put($ridePath, '%PDF test ride');
        }

        $entries[] = [
            'tipo' => $type->value,
            'estado' => $status->value,
            'archivo' => basename($reportPath),
            'bytes' => strlen($report),
            'totalClaves' => 1,
            'totalRides' => $ridePath === null ? 0 : 1,
            'rutasRide' => $ridePath === null ? [] : [$ridePath],
        ];
    }

    Storage::disk('sri')->put($path->manifest(), json_encode([
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'generadoEn' => now()->toIso8601String(),
        'emitidas' => ['descargas' => $entries],
    ], JSON_THROW_ON_ERROR));

    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [$type->value],
        'issued_states' => array_map(static fn (SriIssuedStatus $status): string => $status->value, $statuses),
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'started_at' => now(),
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $xml = str_replace(
        '{{CLAVE}}',
        $keys[0],
        (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml'),
    );
    $gateway = new FakeSriAuthorizationGateway([
        $keys[0] => new AuthorizationResult(
            accessKey: $keys[0],
            status: AuthorizationStatus::Authorized,
            xml: $xml,
        ),
    ]);
    app()->instance(SriAuthorizationGateway::class, $gateway);

    $run = app(ReconcileSriRun::class)->handle($run);
    expect($run->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($run->flow)->toBe(SriSyncFlow::Issued)
        ->and($run->files()->where('s3_key', 'like', '%.txt')->count())->toBe(3)
        ->and($run->files()->where('s3_key', 'like', '%.txt')->where('status', 'available')->count())->toBe(3)
        ->and($run->files()->where('status', 'invalid')->count())->toBe(0);

    $parsed = app(ParseSriRun::class)->handle($run);
    expect($parsed['run']->totals['found'])->toBe(3)
        ->and($parsed['issued_batches'])->toHaveCount(3);

    $result = app(ImportSriRun::class)->handle($parsed['run']);
    $documents = FiscalDocument::query()->orderBy('access_key')->get();

    expect($result['run']->status)->toBe(SriSyncRunStatus::Completed)
        ->and($result['report']->found)->toBe(3)
        ->and($result['report']->imported)->toBe(2)
        ->and($result['report']->updated)->toBe(1)
        ->and($gateway->queries)->toHaveCount(1)
        ->and($documents)->toHaveCount(3)
        ->and($documents->pluck('direction')->unique()->all())->toBe([FiscalDocument::DIRECTION_ISSUED])
        ->and($documents[0]->xml_sha256)->not->toBeNull()
        ->and($documents[0]->ride_path)->toBe($path->ride($type, SriIssuedStatus::Authorized, $keys[0]))
        ->and($documents[1]->status)->toBe('rejected')
        ->and($documents[2]->status)->toBe('pending')
        ->and($documents[1]->xml_sha256)->toBeNull()
        ->and($documents[2]->xml_sha256)->toBeNull();
});

it('reconcilia RIDEs sin descargarlos para calcular checksum y reutiliza los ya verificados', function (): void {
    $type = SriDocumentType::FiscalDocument;
    $status = SriIssuedStatus::Authorized;
    $keys = [
        AccessKeyFactory::make(date: '15092026', sequential: '000000129'),
        AccessKeyFactory::make(date: '15092026', sequential: '000000130'),
    ];
    $path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
    $reportPath = $path->textReport($type, SriSyncFlow::Issued, $status);
    $keysPath = $path->accessKeys($type, SriSyncFlow::Issued, $status);
    $ridePaths = array_map(
        fn (string $key): string => $path->ride($type, $status, $key),
        $keys,
    );
    $report = "resumen\n";
    $keysJson = json_encode([
        'flujo' => 'emitidos',
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'tipo' => $type->value,
        'estado' => $status->value,
        'archivo' => basename($reportPath),
        'total' => count($keys),
        'clavesAcceso' => $keys,
    ], JSON_THROW_ON_ERROR);
    $manifest = json_encode([
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'generadoEn' => now()->toIso8601String(),
        'emitidas' => ['descargas' => [[
            'tipo' => $type->value,
            'estado' => $status->value,
            'archivo' => basename($reportPath),
            'bytes' => strlen($report),
            'totalClaves' => count($keys),
            'totalRides' => count($ridePaths),
            'rutasRide' => $ridePaths,
        ]]],
    ], JSON_THROW_ON_ERROR);

    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [$type->value],
        'issued_states' => [$status->value],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'started_at' => now(),
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $run->files()->create([
        'file_name' => basename($ridePaths[0]),
        's3_key' => $ridePaths[0],
        'document_type' => $type->value,
        'status' => 'available',
    ]);

    $store = Mockery::mock(SriRobotObjectStore::class);
    $store->shouldReceive('exists')->once()->with($path->manifest())->andReturnTrue();
    $store->shouldReceive('read')->once()->with($path->manifest())->andReturn($manifest);
    $store->shouldReceive('read')->once()->with($reportPath)->andReturn($report);
    $store->shouldReceive('read')->once()->with($keysPath)->andReturn($keysJson);
    $store->shouldReceive('keys')
        ->once()
        ->with($path->rideDirectory($type, $status).'/')
        ->andReturn($ridePaths);
    $store->shouldNotReceive('sha256');
    app()->instance(SriRobotObjectStore::class, $store);

    $reconciled = app(ReconcileSriRun::class)->handle($run);
    $rideFiles = $reconciled->files()->whereIn('s3_key', $ridePaths)->get()->keyBy('s3_key');

    expect($reconciled->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($rideFiles)->toHaveCount(2)
        ->and($rideFiles->every(static fn (SriSyncRunFile $file): bool => $file->status->value === 'available'
            && $file->checksum === null))->toBeTrue();
});

it('conserva el resumen sin consultar el SRI cuando el comprobante supera 15 días', function (): void {
    $key = AccessKeyFactory::make(date: '14092026', sequential: '000000126');
    $row = new SriIssuedReportRow(
        accessKey: $key,
        documentType: SriDocumentType::FiscalDocument,
        status: SriIssuedStatus::Authorized,
        issueDate: '2026-09-14',
        authorizationDate: null,
        environment: '2',
        establishment: '001',
        emissionPoint: '001',
        sequential: '000000126',
        subtotalCents: 9000,
        taxCents: 1350,
        totalCents: 10350,
        ridePath: null,
        reportData: [],
    );
    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'issued_states' => ['AUT'],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);
    $gateway = new FakeSriAuthorizationGateway;
    app()->instance(SriAuthorizationGateway::class, $gateway);

    $result = app(ImportSriIssuedRows::class)->handle($run, '2026-09', [$row]);
    $document = FiscalDocument::query()->sole();

    expect($result->found)->toBe(1)
        ->and($gateway->queries)->toBeEmpty()
        ->and($document->source)->toBe(FiscalDocument::SOURCE_SRI_REPORT)
        ->and($document->xml_sha256)->toBeNull();
});

it('reutiliza el XML ya importado sin volver a consultar el SRI', function (): void {
    $key = AccessKeyFactory::make(date: '15092026', sequential: '000000133');
    $xml = str_replace(
        '{{CLAVE}}',
        $key,
        (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml'),
    );
    $gateway = new FakeSriAuthorizationGateway([
        $key => new AuthorizationResult(
            accessKey: $key,
            status: AuthorizationStatus::Authorized,
            xml: $xml,
        ),
    ]);
    app()->instance(SriAuthorizationGateway::class, $gateway);

    $row = new SriIssuedReportRow(
        accessKey: $key,
        documentType: SriDocumentType::FiscalDocument,
        status: SriIssuedStatus::Authorized,
        issueDate: '2026-09-15',
        authorizationDate: null,
        environment: '2',
        establishment: '001',
        emissionPoint: '001',
        sequential: '000000133',
        subtotalCents: 1_000,
        taxCents: 150,
        totalCents: 1_150,
        ridePath: null,
        reportData: [],
    );
    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'issued_states' => ['AUT'],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $first = app(ImportSriIssuedRows::class)->handle($run, '2026-09', [$row]);
    $document = FiscalDocument::query()->sole();

    $retry = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'issued_states' => ['AUT'],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $second = app(ImportSriIssuedRows::class)->handle($retry, '2026-09', [$row]);

    expect($first->fromSri)->toBe(1)
        ->and($second->failed)->toBe(0)
        ->and($second->updated + $second->skipped)->toBe(1)
        ->and($gateway->queries)->toHaveCount(1)
        ->and($document->xml_sha256)->not->toBeNull()
        ->and(FiscalDocument::query()->count())->toBe(1);
});

it('vuelve a consultar el SRI y repara un documento almacenado corrupto', function (): void {
    $key = AccessKeyFactory::make(date: '15092026', sequential: '000000134');
    $xml = str_replace(
        '{{CLAVE}}',
        $key,
        (string) file_get_contents(__DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml'),
    );
    $gateway = new FakeSriAuthorizationGateway([
        $key => new AuthorizationResult(
            accessKey: $key,
            status: AuthorizationStatus::Authorized,
            xml: $xml,
        ),
    ]);
    app()->instance(SriAuthorizationGateway::class, $gateway);

    $row = new SriIssuedReportRow(
        accessKey: $key,
        documentType: SriDocumentType::FiscalDocument,
        status: SriIssuedStatus::Authorized,
        issueDate: '2026-09-15',
        authorizationDate: null,
        environment: '2',
        establishment: '001',
        emissionPoint: '001',
        sequential: '000000134',
        subtotalCents: 1_000,
        taxCents: 150,
        totalCents: 1_150,
        ridePath: null,
        reportData: [],
    );
    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'issued_states' => ['AUT'],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    app(ImportSriIssuedRows::class)->handle($run, '2026-09', [$row]);

    $document = FiscalDocument::query()->sole();
    $document->xml_size = 0;
    $document->save();

    $retry = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'issued_states' => ['AUT'],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $result = app(ImportSriIssuedRows::class)->handle($retry, '2026-09', [$row]);

    expect($result->failed)->toBe(0)
        ->and($result->fromSri)->toBe(1)
        ->and($gateway->queries)->toHaveCount(2)
        ->and($document->refresh()->xml_size)->toBe(strlen($xml));
});

it('prioriza el XML del SRI para retenciones cuando está disponible', function (): void {
    $fixture = (string) file_get_contents(__DIR__.'/../../Fixtures/xml/retention/comprobante-retencion-anidado.xml');
    $templateKey = AccessKeyFactory::make(
        date: '15092026',
        type: SriDocumentType::Withholding->value,
        sequential: '000000131',
    );
    $templateXml = str_replace('{{CLAVE}}', $templateKey, $fixture);
    $issuerRuc = app(SriFiscalDocumentParser::class)->parse($templateXml)->issuerRuc;
    $this->company->update(['ruc' => $issuerRuc]);

    $key = AccessKeyFactory::make(
        date: '15092026',
        type: SriDocumentType::Withholding->value,
        ruc: $issuerRuc,
        sequential: '000000131',
    );
    $xml = str_replace($templateKey, $key, $templateXml);
    $gateway = new FakeSriAuthorizationGateway([
        $key => new AuthorizationResult(
            accessKey: $key,
            status: AuthorizationStatus::Authorized,
            xml: $xml,
        ),
    ]);
    app()->instance(SriAuthorizationGateway::class, $gateway);

    $path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
    $ridePath = $path->ride(SriDocumentType::Withholding, SriIssuedStatus::Authorized, $key);
    Storage::disk('sri')->put($ridePath, '%PDF inválido intencional para verificar la prioridad del XML');

    $row = new SriIssuedReportRow(
        accessKey: $key,
        documentType: SriDocumentType::Withholding,
        status: SriIssuedStatus::Authorized,
        issueDate: '2026-09-15',
        authorizationDate: null,
        environment: '2',
        establishment: '001',
        emissionPoint: '001',
        sequential: '000000131',
        subtotalCents: 0,
        taxCents: 0,
        totalCents: 0,
        ridePath: $ridePath,
        reportData: [],
    );
    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [SriDocumentType::Withholding->value],
        'issued_states' => [SriIssuedStatus::Authorized->value],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $result = app(ImportSriIssuedRows::class)->handle($run, '2026-09', [$row]);
    $document = FiscalDocument::query()->sole();

    expect($result->fromSri)->toBe(1)
        ->and($result->failed)->toBe(0)
        ->and($gateway->queries)->toHaveCount(1)
        ->and($document->source)->toBe(FiscalDocument::SOURCE_SRI_ROBOT)
        ->and($document->retentions()->whereNull('retention_code')->count())->toBe(0)
        ->and($run->files()->where('source', 'sri')->exists())->toBeTrue();

    $retry = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [SriDocumentType::Withholding->value],
        'issued_states' => [SriIssuedStatus::Authorized->value],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $repeat = app(ImportSriIssuedRows::class)->handle($retry, '2026-09', [$row]);

    expect($repeat->failed)->toBe(0)
        ->and($repeat->updated + $repeat->skipped)->toBe(1)
        ->and($gateway->queries)->toHaveCount(1)
        ->and($document->retentions()->count())->toBeGreaterThan(0);
});

it('extrae las retenciones del RIDE si no consulta el XML y conserva la clasificación manual', function (): void {
    config(['sri.authorization.issued_window_days' => -1]);
    $key = AccessKeyFactory::make(
        date: '15092026',
        type: SriDocumentType::Withholding->value,
        sequential: '000000132',
    );
    $path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
    $ridePath = $path->ride(SriDocumentType::Withholding, SriIssuedStatus::Authorized, $key);
    Storage::disk('sri')->put($ridePath, RidePdfFactory::twoTaxTypes($key));

    $row = new SriIssuedReportRow(
        accessKey: $key,
        documentType: SriDocumentType::Withholding,
        status: SriIssuedStatus::Authorized,
        issueDate: '2026-09-15',
        authorizationDate: null,
        environment: '2',
        establishment: '001',
        emissionPoint: '001',
        sequential: '000000132',
        subtotalCents: 0,
        taxCents: 0,
        totalCents: 0,
        ridePath: $ridePath,
        reportData: [],
    );
    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [SriDocumentType::Withholding->value],
        'issued_states' => [SriIssuedStatus::Authorized->value],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $result = app(ImportSriIssuedRows::class)->handle($run, '2026-09', [$row]);
    $document = FiscalDocument::query()->sole();
    $incomeTax = $document->retentions()->where('tax_type', 'IR')->firstOrFail();
    $incomeTax->retention_code = '303A';
    $incomeTax->save();

    $repeat = app(ImportSriIssuedRows::class)->handle($run, '2026-09', [$row]);

    expect($result->fromS3)->toBe(1)
        ->and($result->failed)->toBe(0)
        ->and($document->source)->toBe(FiscalDocument::SOURCE_SRI_RIDE)
        ->and($document->total_cents)->toBe(5_809)
        ->and($document->retentions()->count())->toBe(2)
        ->and($document->retentions()->whereNull('retention_code')->count())->toBe(1)
        ->and($document->retentions()->where('tax_type', 'IR')->value('retention_code'))->toBe('303A')
        ->and($document->retentions()->where('tax_type', 'IVA')->value('document_number'))->toBe('001-001-000000013')
        ->and($document->retentions()->where('tax_type', 'IVA')->firstOrFail()->support_document_date->toDateString())->toBe('2026-11-04')
        ->and($repeat->failed)->toBe(0)
        ->and($repeat->updated + $repeat->skipped)->toBe(1)
        ->and($document->retentions()->where('tax_type', 'IR')->value('retention_code'))->toBe('303A');
});

it('cuenta como fallidas las claves del índice que no se validan en el TXT', function (): void {
    config(['sri.authorization.issued_window_days' => -1]);

    $type = SriDocumentType::FiscalDocument;
    $validKey = AccessKeyFactory::make(date: '15092026', sequential: '000000127');
    $unparsedKey = AccessKeyFactory::make(date: '15092026', sequential: '000000128');
    $path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
    $reportPath = $path->textReport($type, SriSyncFlow::Issued, SriIssuedStatus::Authorized);
    $keysPath = $path->accessKeys($type, SriSyncFlow::Issued, SriIssuedStatus::Authorized);
    $report = issuedReportRow($validKey)."fila\tincompleta\n";

    Storage::disk('sri')->put($reportPath, $report);
    Storage::disk('sri')->put($keysPath, json_encode([
        'flujo' => 'emitidos',
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'tipo' => $type->value,
        'estado' => 'AUT',
        'archivo' => basename($reportPath),
        'total' => 2,
        'clavesAcceso' => [$validKey, $unparsedKey],
    ], JSON_THROW_ON_ERROR));
    Storage::disk('sri')->put($path->manifest(), json_encode([
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'generadoEn' => now()->toIso8601String(),
        'emitidas' => ['descargas' => [[
            'tipo' => $type->value,
            'estado' => 'AUT',
            'archivo' => basename($reportPath),
            'bytes' => strlen($report),
            'totalClaves' => 2,
            'totalRides' => 0,
            'rutasRide' => [],
        ]]],
    ], JSON_THROW_ON_ERROR));

    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [$type->value],
        'issued_states' => ['AUT'],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'started_at' => now(),
        'idempotency_key' => (string) Str::uuid(),
    ]);

    $run = app(ReconcileSriRun::class)->handle($run);
    $result = app(ImportSriRun::class)->handle($run);

    expect($result['run']->status)->toBe(SriSyncRunStatus::Partial)
        ->and($result['run']->totals)->toMatchArray([
            'found' => 2,
            'imported' => 1,
            'failed' => 1,
        ])
        ->and($result['run']->files()->where('error_code', 'invalid_issued_report_row')->count())->toBe(1);
});

function issuedReportRow(
    string $key,
    string $subtotal = '90.00',
    string $tax = '13.50',
    string $total = '103.50',
): string {
    return implode("\t", [
        'COMPROBANTE',
        'SERIE_COMPROBANTE',
        'CLAVE_ACCESO',
        'FECHA_AUTORIZACION',
        'FECHA_EMISION',
        'VALOR_SIN_IMPUESTOS',
        'IVA',
        'IMPORTE_TOTAL',
    ])."\n".implode("\t", [
        'FACTURA',
        substr($key, 24, 3).'-'.substr($key, 27, 3).'-'.substr($key, 30, 9),
        $key,
        '15/09/2026 10:00:00',
        '15/09/2026 10:00:00',
        $subtotal,
        $tax,
        $total,
    ])."\n";
}

it('importa las claves emitidas aunque el manifiesto también traiga recibidos', function (): void {
    // Regresión del run 01M9GS3N415CE32YK4ZRAJ2X5M: el manifiesto mezclaba
    // `descargas` de recibidos con `emitidas.descargas`, la reconciliación
    // registraba los XML de recibidos en el run emitido y el resultado era
    // `completed` con 0/226.
    config(['sri.authorization.issued_window_days' => -1]);

    $type = SriDocumentType::FiscalDocument;
    $status = SriIssuedStatus::Authorized;
    $key = AccessKeyFactory::make(date: '15092026', sequential: '000000140');
    $receivedKey = str_repeat('9', 49);
    $path = new SriRobotObjectPath('dev', $this->company->ruc, '2026-09');
    $reportPath = $path->textReport($type, SriSyncFlow::Issued, $status);
    $report = issuedReportRow($key);

    Storage::disk('sri')->put($reportPath, $report);
    Storage::disk('sri')->put($path->accessKeys($type, SriSyncFlow::Issued, $status), json_encode([
        'flujo' => 'emitidos',
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'tipo' => $type->value,
        'estado' => $status->value,
        'archivo' => basename($reportPath),
        'total' => 1,
        'clavesAcceso' => [$key],
    ], JSON_THROW_ON_ERROR));

    Storage::disk('sri')->put($path->manifest(), json_encode([
        'ambiente' => 'dev',
        'ruc' => $this->company->ruc,
        'periodo' => '2026-09',
        'generadoEn' => now()->toIso8601String(),
        'ejecucion' => [
            'origen' => 'autotributo',
            'run_id' => null,
            'event_id' => null,
            'estado' => 'ok',
            'generadoEn' => now()->toIso8601String(),
        ],
        'descargas' => [[
            'tipo' => $type->value,
            'claveTxt' => $path->textReport($type),
            'bytes' => 10,
            'totalClaves' => 1,
        ]],
        'emitidas' => ['descargas' => [[
            'tipo' => $type->value,
            'estado' => $status->value,
            'claveTxt' => $reportPath,
            'bytes' => strlen($report),
            'totalClaves' => 1,
            'totalRides' => 0,
            'rutasRide' => [],
        ]]],
    ], JSON_THROW_ON_ERROR));

    $run = SriSyncRun::create([
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Invoking,
        'flow' => SriSyncFlow::Issued,
        'periods' => ['2026-09'],
        'document_types' => [$type->value],
        'issued_states' => [$status->value],
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'started_at' => now(),
        'idempotency_key' => (string) Str::uuid(),
    ]);

    // El manifiesto se atribuye al run por `run_id`.
    $manifest = json_decode(Storage::disk('sri')->get($path->manifest()), true);
    $manifest['ejecucion']['run_id'] = $run->public_id;
    $manifest['ejecucion']['event_id'] = null;
    Storage::disk('sri')->put($path->manifest(), json_encode($manifest, JSON_THROW_ON_ERROR));

    // Reproduce el estado del run real: la recuperación de XML había dejado
    // XML de recibidos registrados dentro del run emitido.
    foreach ([$receivedKey, str_repeat('8', 49)] as $receivedXmlKey) {
        $run->files()->create([
            'tenant_id' => $this->tenant->id,
            'file_name' => $receivedXmlKey.'.xml',
            's3_key' => $path->xml($type, $receivedXmlKey),
            'document_type' => $type->value,
            'status' => 'available',
        ]);
    }

    $run = app(ReconcileSriRun::class)->handle($run);

    expect($run->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($run->files()->where('s3_key', $path->accessKeys($type, SriSyncFlow::Issued, $status))->exists())->toBeTrue()
        ->and($run->files()->where('s3_key', 'like', '%-emitidas-%-xml/%')->exists())->toBeFalse()
        ->and($run->files()->where('s3_key', $reportPath)->where('status', 'available')->exists())->toBeTrue();

    $result = app(ImportSriRun::class)->handle($run);

    expect($result['run']->status)->toBe(SriSyncRunStatus::Completed)
        ->and($result['run']->totals['found'])->toBe(1)
        ->and($result['run']->totals['imported'])->toBe(1)
        ->and(FiscalDocument::query()->where('access_key', $key)->exists())->toBeTrue()
        ->and(FiscalDocument::query()->where('access_key', $receivedKey)->exists())->toBeFalse();
});
