<?php

declare(strict_types=1);

use App\Domain\Classification\Enums\LlmCallStatus;
use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Classification\Models\LlmCall;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\DeclarationLineEntry;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItemTax;
use App\Domain\FiscalDocuments\Models\FiscalDocumentPayment;
use App\Domain\FiscalDocuments\Models\FiscalDocumentRelation;
use App\Domain\FiscalDocuments\Models\FiscalDocumentTax;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriRobotCallback;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'children-models']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('relaciona impuestos de cabecera y de línea con su comprobante', function (): void {
    $headerTax = FiscalDocumentTax::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $this->document->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 10_000,
        'amount_cents' => 1_500,
    ]);

    $item = FiscalDocumentItem::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $this->document->id,
        'line_number' => 1,
        'description' => 'Servicio de prueba',
        'normalized_description' => 'servicio de prueba',
        'quantity' => 1,
        'unit_price' => 100,
        'subtotal_cents' => 10_000,
        'total_cents' => 11_500,
    ]);

    $itemTax = FiscalDocumentItemTax::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_item_id' => $item->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 10_000,
        'amount_cents' => 1_500,
    ]);

    expect($headerTax->fiscal_document->is($this->document))->toBeTrue()
        ->and($headerTax->base_cents)->toBe(10_000)
        ->and($itemTax->fiscalDocumentItem->is($item))->toBeTrue()
        ->and($itemTax->amount_cents)->toBe(1_500);
});

it('guarda las formas de pago del comprobante', function (): void {
    $payment = FiscalDocumentPayment::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $this->document->id,
        'payment_method' => '20',
        'total_cents' => 11_500,
        'term_days' => 30,
        'due_date' => '2026-10-15',
    ]);

    expect($payment->fiscalDocument->is($this->document))->toBeTrue()
        ->and($payment->total_cents)->toBe(11_500)
        ->and($payment->term_days)->toBe(30)
        ->and($payment->due_date?->toDateString())->toBe('2026-10-15');
});

it('enlaza una nota de crédito con el documento que modifica', function (): void {
    $relation = FiscalDocumentRelation::query()->create([
        'tenant_id' => $this->tenant->id,
        'source_fiscal_document_id' => $this->document->id,
        'related_access_key' => str_repeat('9', 49),
        'relation_type' => FiscalDocumentRelation::TYPE_CREDIT_NOTE,
        'reason' => 'Devolución',
    ]);

    expect($relation->sourceDocument->is($this->document))->toBeTrue()
        ->and($relation->relation_type)->toBe('credit_note');
});

it('registra llamadas al clasificador con su coste en micros', function (): void {
    $call = LlmCall::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'purpose' => 'classification',
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'input_hash' => str_repeat('a', 64),
        'input_tokens' => 100,
        'output_tokens' => 20,
        'cost_micros' => 1_250,
        'latency_ms' => 300,
        'status' => LlmCallStatus::Success,
    ]);

    expect($call->status)->toBe(LlmCallStatus::Success)
        ->and($call->cost_micros)->toBe(1_250)
        ->and($call->created_at)->not->toBeNull()
        ->and($call->updated_at)->toBeNull();
});

it('vincula la clasificación con la llamada que la generó', function (): void {
    $call = LlmCall::query()->create([
        'tenant_id' => $this->tenant->id,
        'purpose' => 'classification',
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'input_hash' => str_repeat('b', 64),
        'status' => LlmCallStatus::Success,
    ]);

    $category = ExpenseCategory::query()->create([
        'code' => 'test-category',
        'name' => 'Categoría de prueba',
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    $item = FiscalDocumentItem::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $this->document->id,
        'line_number' => 1,
        'description' => 'Servicio clasificado',
        'normalized_description' => 'servicio clasificado',
    ]);

    $classification = Classification::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_item_id' => $item->id,
        'expense_category_id' => $category->id,
        'llm_call_id' => $call->id,
        'method' => 'llm',
        'status' => 'suggested',
    ]);

    expect($call->classification?->is($classification))->toBeTrue();
});

it('relaciona los archivos del run y expone su éxito', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => [],
        'idempotency_key' => 'children-models',
        'totals' => [],
    ]);

    $file = SriSyncRunFile::query()->create([
        'tenant_id' => $this->tenant->id,
        'run_id' => $run->id,
        'file_name' => 'claves.txt',
        's3_key' => 'sri/run/claves.txt',
        'status' => SriSyncRunFileStatus::Processed,
        'import_outcome' => SriImportOutcome::Created,
    ]);

    expect($file->run->is($run))->toBeTrue()
        ->and($file->status)->toBe(SriSyncRunFileStatus::Processed)
        ->and($file->import_outcome)->toBe(SriImportOutcome::Created)
        ->and($file->isSuccessful())->toBeTrue();
});

it('guarda el callback del robot y lo correlaciona con el run', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => [],
        'idempotency_key' => 'children-callback',
        'totals' => [],
    ]);

    $callback = SriRobotCallback::query()->create([
        'event_id' => 'evt-1',
        'run_id' => $run->id,
        'status' => 'completed',
        'ruc' => '1790016919001',
        'periods' => ['2026-09'],
        'payload' => ['status' => 'completed'],
        'signature_timestamp' => 1_700_000_000,
        'received_at' => now(),
    ]);

    expect($callback->run?->is($run))->toBeTrue()
        ->and($callback->periods)->toBe(['2026-09'])
        ->and($callback->payload)->toBe(['status' => 'completed'])
        ->and($callback->signature_timestamp)->toBe(1_700_000_000);
});

it('guarda las líneas de una declaración con su importe en centavos', function (): void {
    $declaration = TaxDeclaration::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'form_code' => '104',
        'year' => 2026,
        'month' => 9,
        'version' => 1,
        'status' => 'draft',
        'payload' => [],
        'checksum' => str_repeat('c', 64),
    ]);

    $entry = DeclarationLineEntry::query()->create([
        'tenant_id' => $this->tenant->id,
        'tax_declaration_id' => $declaration->id,
        'line_code' => '480',
        'source_type' => 'period_aggregate',
        'source_id' => 5,
        'amount_cents' => 12_345,
    ]);

    expect($entry->declaration->is($declaration))->toBeTrue()
        ->and($entry->amount_cents)->toBe(12_345)
        ->and($entry->source_id)->toBe(5);
});
