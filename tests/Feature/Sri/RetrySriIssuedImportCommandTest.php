<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Jobs\ProcessSriRunJob;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

uses(RefreshDatabase::class);

beforeEach(function (): void {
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

it('crea un nuevo run y encola la reimportación sin invocar el robot', function (): void {
    Bus::fake();

    $source = SriSyncRun::create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Failed,
        'date_from' => '2026-11-01',
        'date_to' => '2026-11-30',
        'periods' => ['2026-11'],
        'document_types' => ['01', '07'],
        'flow' => SriSyncFlow::Issued,
        'issued_states' => ['AUT', 'NAT', 'PPR'],
        'idempotency_key' => 'failed-issued-import',
        'error_code' => 'import_failed',
        'totals' => ['found' => 649, 'imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 649],
    ]);

    foreach ([
        ['manifest.json', 'dev/1758871873001/2026-11/manifest.json', null, SriSyncRunFileStatus::Processed],
        ['facturas-emitidas-2026-11-autorizados.txt', 'dev/1758871873001/2026-11/facturas-emitidas-2026-11-autorizados.txt', SriDocumentType::FiscalDocument, SriSyncRunFileStatus::Processed],
        ['facturas-emitidas-2026-11-autorizados-claves.json', 'dev/1758871873001/2026-11/facturas-emitidas-2026-11-autorizados-claves.json', SriDocumentType::FiscalDocument, SriSyncRunFileStatus::Processed],
        ['comprobante.pdf', 'dev/1758871873001/2026-11/rides/comprobante.pdf', SriDocumentType::FiscalDocument, SriSyncRunFileStatus::Available],
        ['resultado.json', 'dev/1758871873001/2026-11/emitidas-importadas/facturas/autorizados/resultado.json', SriDocumentType::FiscalDocument, SriSyncRunFileStatus::Processed],
    ] as [$fileName, $s3Key, $type, $status]) {
        $source->files()->create([
            'tenant_id' => $this->tenant->id,
            'file_name' => $fileName,
            's3_key' => $s3Key,
            'document_type' => $type?->value,
            'status' => $status,
        ]);
    }

    $this->artisan('sri:retry-issued-import', ['run' => $source->public_id])
        ->expectsOutputToContain('encolada desde los archivos existentes en S3')
        ->assertSuccessful();

    $retry = SriSyncRun::query()
        ->where('idempotency_key', 'retry-issued-import-'.$source->id)
        ->firstOrFail();

    expect($source->refresh()->status)->toBe(SriSyncRunStatus::Failed)
        ->and($retry->status)->toBe(SriSyncRunStatus::Parsing)
        ->and($retry->flow)->toBe(SriSyncFlow::Issued)
        ->and($retry->totals['found'])->toBe(649)
        ->and($retry->files()->count())->toBe(4)
        ->and($retry->files()->where('status', SriSyncRunFileStatus::Available)->count())->toBe(4)
        ->and($retry->files()->where('s3_key', 'like', '%/emitidas-importadas/%')->exists())->toBeFalse();

    Bus::assertDispatched(ProcessSriRunJob::class, fn (ProcessSriRunJob $job): bool => $job->runId === $retry->id);
});

it('reintenta solo los tipos con fallos registrados en un run parcial', function (): void {
    Bus::fake();

    $source = SriSyncRun::create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Partial,
        'date_from' => '2026-11-01',
        'date_to' => '2026-11-30',
        'periods' => ['2026-11'],
        'document_types' => ['01', '07'],
        'flow' => SriSyncFlow::Issued,
        'issued_states' => ['AUT', 'NAT', 'PPR'],
        'idempotency_key' => 'partial-issued-import',
        'error_code' => 'partial_import',
        'totals' => ['found' => 2, 'imported' => 1, 'updated' => 0, 'skipped' => 0, 'failed' => 1],
    ]);

    foreach ([
        ['manifest.json', 'dev/1758871873001/2026-11/manifest.json', null, SriSyncRunFileStatus::Processed],
        ['facturas.txt', 'dev/1758871873001/2026-11/facturas-emitidas-2026-11-autorizados.txt', SriDocumentType::FiscalDocument, SriSyncRunFileStatus::Processed],
        ['facturas-claves.json', 'dev/1758871873001/2026-11/facturas-emitidas-2026-11-autorizados-claves.json', SriDocumentType::FiscalDocument, SriSyncRunFileStatus::Processed],
        ['retenciones.txt', 'dev/1758871873001/2026-11/retenciones-emitidas-2026-11-autorizados.txt', SriDocumentType::Withholding, SriSyncRunFileStatus::Processed],
        ['retenciones-claves.json', 'dev/1758871873001/2026-11/retenciones-emitidas-2026-11-autorizados-claves.json', SriDocumentType::Withholding, SriSyncRunFileStatus::Processed],
        ['retencion.pdf', 'dev/1758871873001/2026-11/rides/retencion.pdf', SriDocumentType::Withholding, SriSyncRunFileStatus::Available],
    ] as [$fileName, $s3Key, $type, $status]) {
        $source->files()->create([
            'tenant_id' => $this->tenant->id,
            'file_name' => $fileName,
            's3_key' => $s3Key,
            'document_type' => $type?->value,
            'status' => $status,
        ]);
    }

    $source->files()->create([
        'tenant_id' => $this->tenant->id,
        'file_name' => 'successful.json',
        's3_key' => 'dev/1758871873001/2026-11/emitidas-importadas/facturas/autorizados/successful.json',
        'document_type' => SriDocumentType::FiscalDocument,
        'status' => SriSyncRunFileStatus::Processed,
        'import_outcome' => 'created',
    ]);
    $source->files()->create([
        'tenant_id' => $this->tenant->id,
        'file_name' => 'failed.json',
        's3_key' => 'dev/1758871873001/2026-11/emitidas-importadas/retenciones/autorizados/failed.json',
        'document_type' => SriDocumentType::Withholding,
        'status' => SriSyncRunFileStatus::Invalid,
        'error_code' => 'issued_retention_data_unavailable',
    ]);

    $this->artisan('sri:retry-issued-import', ['run' => $source->public_id])
        ->expectsOutputToContain('encolada desde los archivos existentes en S3')
        ->assertSuccessful();

    $retry = SriSyncRun::query()
        ->where('idempotency_key', 'retry-issued-import-'.$source->id)
        ->firstOrFail();

    expect($source->refresh()->status)->toBe(SriSyncRunStatus::Partial)
        ->and($retry->document_types)->toBe(['07'])
        ->and($retry->totals['found'])->toBe(1)
        ->and($retry->files()->count())->toBe(4)
        ->and($retry->files()->where('document_type', SriDocumentType::FiscalDocument)->exists())->toBeFalse();

    Bus::assertDispatched(ProcessSriRunJob::class, fn (ProcessSriRunJob $job): bool => $job->runId === $retry->id);
});

it('permite refrescar un run completado desde sus artefactos S3', function (): void {
    Bus::fake();

    $source = SriSyncRun::create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Completed,
        'date_from' => '2026-11-01',
        'date_to' => '2026-11-30',
        'periods' => ['2026-11'],
        'document_types' => ['07'],
        'flow' => SriSyncFlow::Issued,
        'issued_states' => ['AUT', 'NAT', 'PPR'],
        'idempotency_key' => 'completed-issued-import',
        'totals' => ['found' => 64, 'imported' => 64, 'updated' => 0, 'skipped' => 0, 'failed' => 0],
    ]);

    foreach ([
        ['manifest.json', 'dev/1758871873001/2026-11/manifest.json', null, SriSyncRunFileStatus::Processed],
        ['retenciones.txt', 'dev/1758871873001/2026-11/retenciones-emitidas-2026-11-autorizados.txt', SriDocumentType::Withholding, SriSyncRunFileStatus::Processed],
        ['retenciones-claves.json', 'dev/1758871873001/2026-11/retenciones-emitidas-2026-11-autorizados-claves.json', SriDocumentType::Withholding, SriSyncRunFileStatus::Processed],
        ['retencion.pdf', 'dev/1758871873001/2026-11/rides/retencion.pdf', SriDocumentType::Withholding, SriSyncRunFileStatus::Available],
    ] as [$fileName, $s3Key, $type, $status]) {
        $source->files()->create([
            'tenant_id' => $this->tenant->id,
            'file_name' => $fileName,
            's3_key' => $s3Key,
            'document_type' => $type?->value,
            'status' => $status,
        ]);
    }

    $source->files()->create([
        'tenant_id' => $this->tenant->id,
        'file_name' => 'imported.json',
        's3_key' => 'dev/1758871873001/2026-11/emitidas-importadas/retenciones/autorizados/imported.json',
        'document_type' => SriDocumentType::Withholding,
        'status' => SriSyncRunFileStatus::Processed,
        'source' => 'ride',
        'import_outcome' => 'created',
    ]);

    $this->artisan('sri:retry-issued-import', [
        'run' => $source->public_id,
        '--refresh' => true,
    ])
        ->expectsOutputToContain('encolada desde los archivos existentes en S3')
        ->assertSuccessful();

    $retry = SriSyncRun::query()
        ->where('idempotency_key', 'refresh-issued-import-'.$source->id)
        ->firstOrFail();

    expect($source->refresh()->status)->toBe(SriSyncRunStatus::Completed)
        ->and($retry->document_types)->toBe(['07'])
        ->and($retry->totals['found'])->toBe(64)
        ->and($retry->files()->count())->toBe(4)
        ->and($retry->files()->where('s3_key', 'like', '%/emitidas-importadas/%')->exists())->toBeFalse();

    Bus::assertDispatched(ProcessSriRunJob::class, fn (ProcessSriRunJob $job): bool => $job->runId === $retry->id);
});
