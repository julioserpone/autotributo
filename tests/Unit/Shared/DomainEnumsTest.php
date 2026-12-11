<?php

declare(strict_types=1);

use App\Domain\Companies\Enums\TaxRegime;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Sri\Data\SriChunkImportResult;
use App\Domain\Sri\Data\SriRetentionData;
use App\Domain\Sri\Exceptions\SriXmlException;

it('etiqueta cada régimen tributario', function (): void {
    expect(TaxRegime::General->label())->toBe('Régimen general')
        ->and(TaxRegime::RimpeEmprendedor->label())->toBe('RIMPE emprendedor')
        ->and(TaxRegime::RimpeNegocioPopular->label())->toBe('RIMPE negocio popular')
        ->and(TaxRegime::PersonaNatural->label())->toBe('Persona natural')
        ->and(TaxRegime::Sociedad->label())->toBe('Sociedad');
});

it('describe el ciclo de vida de una declaración', function (): void {
    expect(DeclarationStatus::Draft->label())->toBe('Borrador')
        ->and(DeclarationStatus::InReview->label())->toBe('En revisión')
        ->and(DeclarationStatus::Approved->label())->toBe('Aprobada')
        ->and(DeclarationStatus::Filed->label())->toBe('Presentada')
        ->and(DeclarationStatus::Superseded->label())->toBe('Reemplazada');
});

it('valida las transiciones de una declaración', function (): void {
    expect(DeclarationStatus::Draft->canTransitionTo(DeclarationStatus::InReview))->toBeTrue()
        ->and(DeclarationStatus::InReview->canTransitionTo(DeclarationStatus::Draft))->toBeTrue()
        ->and(DeclarationStatus::InReview->canTransitionTo(DeclarationStatus::Approved))->toBeTrue()
        ->and(DeclarationStatus::Approved->canTransitionTo(DeclarationStatus::Filed))->toBeTrue()
        ->and(DeclarationStatus::Filed->canTransitionTo(DeclarationStatus::Superseded))->toBeTrue()
        ->and(DeclarationStatus::Draft->canTransitionTo(DeclarationStatus::Filed))->toBeFalse()
        ->and(DeclarationStatus::Superseded->canTransitionTo(DeclarationStatus::Draft))->toBeFalse()
        ->and(DeclarationStatus::Draft->canTransitionTo(DeclarationStatus::Draft))->toBeFalse();
});

it('marca los estados bloqueados y finales', function (): void {
    expect(DeclarationStatus::Approved->isLocked())->toBeTrue()
        ->and(DeclarationStatus::Filed->isLocked())->toBeTrue()
        ->and(DeclarationStatus::Superseded->isLocked())->toBeTrue()
        ->and(DeclarationStatus::Draft->isLocked())->toBeFalse()
        ->and(DeclarationStatus::Filed->isFinal())->toBeTrue()
        ->and(DeclarationStatus::Superseded->isFinal())->toBeTrue()
        ->and(DeclarationStatus::Approved->isFinal())->toBeFalse()
        ->and(DeclarationStatus::lockedValues())->toBe(['approved', 'filed', 'superseded']);
});

it('agrega resultados parciales de importación por lote', function (): void {
    $empty = SriChunkImportResult::empty();

    expect($empty->toTotals())->toBe([
        'found' => 0,
        'imported' => 0,
        'updated' => 0,
        'skipped' => 0,
        'failed' => 0,
    ]);

    $merged = $empty->merge(new SriChunkImportResult(found: 3, imported: 2, skipped: 1, fromS3: 2));

    expect($merged->found)->toBe(3)
        ->and($merged->stored())->toBe(3)
        ->and($merged->fromS3)->toBe(2)
        ->and($merged->toTotals()['imported'])->toBe(2);
});

it('identifica las retenciones de impuesto a la renta', function (): void {
    $retention = new SriRetentionData(
        taxType: 'IR',
        retentionCode: '303',
        baseCents: 10_000,
        rate: '10',
        amountCents: 1_000,
        supportDocumentType: '01',
        supportDocumentNumber: '001-001-000000123',
        supportDocumentDate: '2026-09-10',
    );

    expect($retention->isIncomeTax())->toBeTrue()
        ->and($retention->amountCents)->toBe(1_000);

    $iva = new SriRetentionData('IVA', null, 5_000, '10', 500, '01', '001', '2026-09-10');

    expect($iva->isIncomeTax())->toBeFalse()
        ->and($iva->retentionCode)->toBeNull();
});

it('describe los errores de lectura de XML sin exponer el documento', function (): void {
    $previous = new RuntimeException('inner');

    expect(SriXmlException::unreadable($previous)->getPrevious())->toBe($previous)
        ->and(SriXmlException::unsupportedDocumentType('05')->getMessage())->toContain('05')
        ->and(SriXmlException::unsafe()->getMessage())->toContain('declaraciones no permitidas')
        ->and(SriXmlException::tooLarge()->getMessage())->toContain('tamaño máximo');
});
