<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentRelation;
use App\Domain\Sri\Actions\PersistSriFiscalDocument;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Sri\AccessKeyFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
    $this->context = app(TenantContext::class);
    $this->context->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1758871873001',
    ]);

    $this->persist = app(PersistSriFiscalDocument::class);
    $this->parser = app(SriFiscalDocumentParser::class);
});

afterEach(function (): void {
    $this->context->end();
});

/**
 * Carga el fixture de la nota y sustituye los dos marcadores: la propia clave
 * de la nota y la clave del documento que modifica.
 */
function adjustmentXml(string $fixture, string $noteKey, string $originKey): string
{
    $xml = (string) file_get_contents(__DIR__.'/../../Fixtures/xml/'.$fixture);

    return str_replace(['{{CLAVE}}', '{{CLAVE_ORIGEN}}'], [$noteKey, $originKey], $xml);
}

/**
 * Ingiere la nota por el camino real y devuelve el modelo recargado con sus
 * relaciones, sin la caché de carga del objeto devuelto por la acción.
 */
function ingestAdjustment(object $test, string $xml): FiscalDocument
{
    $result = $test->persist->handle($test->company, $test->parser->parse($xml), $xml);

    return $result->fiscal_document->load('relatedDocuments');
}

it('persiste la relación de una nota de crédito con su factura', function (): void {
    $originKey = AccessKeyFactory::make(sequential: '000000009');
    $noteKey = AccessKeyFactory::make(sequential: '000000124');

    $document = ingestAdjustment($this, adjustmentXml('credit_note/nota-credito.xml', $noteKey, $originKey));

    expect($document->relatedDocuments)->toHaveCount(1)
        ->and($document->relatedDocuments->first()->related_access_key)->toBe($originKey)
        ->and($document->relatedDocuments->first()->relation_type)->toBe(FiscalDocumentRelation::TYPE_CREDIT_NOTE)
        ->and($document->relatedDocuments->first()->reason)->toBe('Devolución de servicios')
        ->and($document->relatedDocuments->first()->tenant_id)->toBe($this->tenant->id);
});

it('persiste la relación de una nota de débito', function (): void {
    $originKey = AccessKeyFactory::make(sequential: '000000009');
    $noteKey = AccessKeyFactory::make(sequential: '000000125');

    $document = ingestAdjustment($this, adjustmentXml('debit_note/nota-debito.xml', $noteKey, $originKey));

    expect($document->relatedDocuments)->toHaveCount(1)
        ->and($document->relatedDocuments->first()->relation_type)
        ->toBe(FiscalDocumentRelation::TYPE_DEBIT_NOTE);
});

it('no deja relación cuando la nota no declara numDocModificado', function (): void {
    $noteKey = AccessKeyFactory::make(sequential: '000000126');
    $xml = adjustmentXml('credit_note/nota-credito.xml', $noteKey, AccessKeyFactory::make());
    $xml = str_replace(
        ['<infoNotaModificada>', '</infoNotaModificada>', '<numDocModificado>'],
        ['<!--', '-->', '<claveInexistente>'],
        $xml,
    );

    $document = ingestAdjustment($this, $xml);

    expect($document->relatedDocuments)->toHaveCount(0);
});

it('actualiza la relación al reimportar el mismo XML con otra factura', function (): void {
    $firstKey = AccessKeyFactory::make(sequential: '000000009');
    $noteKey = AccessKeyFactory::make(sequential: '000000127');

    ingestAdjustment($this, adjustmentXml('credit_note/nota-credito.xml', $noteKey, $firstKey));

    $secondKey = AccessKeyFactory::make(sequential: '000000010');
    $result = $this->persist->handle(
        $this->company,
        $this->parser->parse(adjustmentXml('credit_note/nota-credito.xml', $noteKey, $secondKey)),
        adjustmentXml('credit_note/nota-credito.xml', $noteKey, $secondKey),
    );

    expect($result->outcome)->toBe(SriImportOutcome::Updated)
        ->and($result->fiscal_document->relatedDocuments()->count())->toBe(1)
        ->and($result->fiscal_document->relatedDocuments()->first()->related_access_key)->toBe($secondKey);
});

it('mantiene la relación tras una reimportación idéntica sin refrescar hijos', function (): void {
    $originKey = AccessKeyFactory::make(sequential: '000000009');
    $noteKey = AccessKeyFactory::make(sequential: '000000128');
    $xml = adjustmentXml('credit_note/nota-credito.xml', $noteKey, $originKey);

    ingestAdjustment($this, $xml);

    $second = $this->persist->handle($this->company, $this->parser->parse($xml), $xml);

    expect($second->outcome)->toBe(SriImportOutcome::Skipped)
        ->and($second->fiscal_document->relatedDocuments()->count())->toBe(1);
});

it('mantiene las relaciones aisladas entre tenants', function (): void {
    $originKey = AccessKeyFactory::make(sequential: '000000009');
    $noteKey = AccessKeyFactory::make(sequential: '000000129');
    $xml = adjustmentXml('credit_note/nota-credito.xml', $noteKey, $originKey);

    ingestAdjustment($this, $xml);

    $otherTenant = Tenant::factory()->create();
    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '1758871873001',
    ]);
    app(TenantContext::class)->initialize($otherTenant);

    $other = $this->persist->handle($otherCompany, $this->parser->parse($xml), $xml);

    expect($other->fiscal_document->relatedDocuments()->count())->toBe(1)
        ->and($other->fiscal_document->relatedDocuments()->first()->tenant_id)->toBe($otherTenant->id);
});
