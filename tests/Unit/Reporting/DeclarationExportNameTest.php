<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Reporting\Models\Export;
use App\Domain\Reporting\Support\DeclarationExportName;

it('genera el nombre predecible del PDF del 104', function (): void {
    expect(DeclarationExportName::make('104', '1790016919001', 2026, 9, 3, 'pdf'))
        ->toBe('104-1790016919001-2026-09-v3.pdf');
});

it('genera el nombre predecible del Excel con la misma base', function (): void {
    expect(DeclarationExportName::make('104', '1790016919001', 2026, 12, 12, 'xlsx'))
        ->toBe('104-1790016919001-2026-12-v12.xlsx');
});

it('normaliza el RUC y la extensión', function (): void {
    expect(DeclarationExportName::make('103', '1790016919001', 2026, 1, 1, '.PDF'))
        ->toBe('103-1790016919001-2026-01-v1.pdf');
});

it('rechaza extensiones y RUC vacíos', function (): void {
    expect(fn (): string => DeclarationExportName::make('104', '1790016919001', 2026, 9, 1, 'csv'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn (): string => DeclarationExportName::make('104', '   ', 2026, 9, 1, 'pdf'))
        ->toThrow(InvalidArgumentException::class);
});

it('usa el RUC del payload de la declaración', function (): void {
    $declaration = new TaxDeclaration([
        'form_code' => '104',
        'year' => 2026,
        'month' => 9,
        'version' => 2,
        'payload' => ['company' => ['ruc' => '1790016919001']],
    ]);

    expect(DeclarationExportName::for($declaration, 'pdf'))
        ->toBe('104-1790016919001-2026-09-v2.pdf');

    $company = new Company(['ruc' => '0990000018001']);
    $declaration->setRelation('company', $company);
    $declaration->payload = [];

    expect(DeclarationExportName::for($declaration, 'xlsx'))
        ->toBe('104-0990000018001-2026-09-v2.xlsx');
});

it('traduce el formato al tipo almacenado en exports', function (): void {
    expect(DeclarationExportName::typeForFormat('pdf'))->toBe(Export::TYPE_DECLARATION_PDF)
        ->and(DeclarationExportName::typeForFormat('xlsx'))->toBe(Export::TYPE_DECLARATION_XLSX);

    expect(fn (): string => DeclarationExportName::typeForFormat('docx'))
        ->toThrow(InvalidArgumentException::class);
});
