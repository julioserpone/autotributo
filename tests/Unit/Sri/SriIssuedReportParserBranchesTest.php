<?php

declare(strict_types=1);

use App\Domain\Sri\Data\SriIssuedPeriodBatch;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Parsers\SriIssuedReportParser;
use Tests\Support\Sri\AccessKeyFactory;

function issuedBranchHeader(array $omit = []): string
{
    $columns = [
        'COMPROBANTE',
        'SERIE_COMPROBANTE',
        'CLAVE_ACCESO',
        'FECHA_AUTORIZACION',
        'FECHA_EMISION',
        'VALOR_SIN_IMPUESTOS',
        'IVA',
        'IMPORTE_TOTAL',
    ];

    return implode("\t", array_values(array_diff($columns, $omit)));
}

function issuedBranchRow(string $key, array $overrides = []): string
{
    $base = [
        'FACTURA',
        substr($key, 24, 3).'-'.substr($key, 27, 3).'-'.substr($key, 30, 9),
        $key,
        '15/09/2026 10:00:00',
        '15/09/2026 10:00:00',
        '90.00',
        '13.50',
        '103.50',
    ];

    return implode("\t", array_replace($base, $overrides));
}

function issuedBranchParse(
    string $contents,
    array $listedKeys,
    string $period = '2026-09',
    SriDocumentType $type = SriDocumentType::FiscalDocument,
): SriIssuedPeriodBatch {
    return app(SriIssuedReportParser::class)->parse(
        contents: $contents,
        period: $period,
        companyRuc: '1758871873001',
        type: $type,
        status: SriIssuedStatus::Authorized,
        listedKeys: $listedKeys,
    );
}

it('rechaza un reporte sin una columna obligatoria', function (): void {
    expect(fn () => issuedBranchParse(issuedBranchHeader(['SERIE_COMPROBANTE'])."\n", []))
        ->toThrow(InvalidArgumentException::class, 'no contiene la columna SERIE_COMPROBANTE');
});

it('marca como inválidas las filas con clave de otro tipo, fecha o serie', function (): void {
    $otherType = AccessKeyFactory::make(type: '04', sequential: '000000002');
    $wrongDate = AccessKeyFactory::make(sequential: '000000003');
    $wrongSerie = AccessKeyFactory::make(sequential: '000000004');

    $report = issuedBranchHeader()."\n"
        .issuedBranchRow($otherType)."\n"
        .issuedBranchRow($wrongDate, [4 => '16/09/2026 10:00:00'])."\n"
        .issuedBranchRow($wrongSerie, [1 => '001-001-000000999'])."\n";

    $batch = issuedBranchParse($report, []);

    expect($batch->rows)->toBe([])
        ->and($batch->invalidRows)->toHaveCount(3)
        ->and($batch->invalidRows[0])->toContain('no corresponde al RUC, tipo o período')
        ->and($batch->invalidRows[1])->toContain('La fecha de emisión no coincide')
        ->and($batch->invalidRows[2])->toContain('La serie del reporte no coincide');
});

it('reporta claves duplicadas y no listadas', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000005');
    $report = issuedBranchHeader()."\n".issuedBranchRow($key)."\n".issuedBranchRow($key)."\n";

    $batch = issuedBranchParse($report, []);

    expect($batch->rows)->toBe([])
        ->and($batch->unlistedAccessKeys)->toBe([$key])
        ->and($batch->invalidRows)->toContain("Clave duplicada en el reporte: {$key}.");
});

it('acepta una fecha de autorización vacía', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000006');
    $report = issuedBranchHeader()."\n".issuedBranchRow($key, [3 => ''])."\n";

    $batch = issuedBranchParse($report, [$key]);

    expect($batch->rows)->toHaveCount(1)
        ->and($batch->rows[0]->authorizationDate)->toBeNull();
});

it('marca como inválida una fecha de emisión o autorización mal formada', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000007');
    $report = issuedBranchHeader()."\n"
        .issuedBranchRow($key, [4 => '31/02/2026 10:00:00'])."\n"
        .issuedBranchRow($key, [3 => '31/02/2026 10:00:00'])."\n";

    $batch = issuedBranchParse($report, [$key]);

    expect($batch->rows)->toBe([])
        ->and($batch->invalidRows[0])->toContain('fecha de emisión inválida')
        ->and($batch->invalidRows[1])->toContain('fecha de autorización inválida');
});

it('marca como inválidas las filas sin número de columnas suficiente', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000008');
    $report = issuedBranchHeader()."\n".$key."\n";

    $batch = issuedBranchParse($report, [$key]);

    expect($batch->rows)->toBe([])
        ->and($batch->invalidRows[0])->toContain('número de columnas inválido');
});

it('marca importes inválidos y fuera de rango', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000009');
    $overflow = AccessKeyFactory::make(sequential: '000000011');

    $report = issuedBranchHeader()."\n"
        .issuedBranchRow($key, [5 => '1.2.3'])."\n"
        .issuedBranchRow($overflow, [6 => '99999999999999999999'])."\n";

    $batch = issuedBranchParse($report, [$key, $overflow]);

    expect($batch->rows)->toBe([])
        ->and($batch->invalidRows[0])->toContain('Importe inválido en el reporte')
        ->and($batch->invalidRows[1])->toContain('Importe fuera del rango permitido');
});

it('detecta el desbordamiento al sumar el total de una nota de crédito', function (): void {
    $key = AccessKeyFactory::make(
        date: '15092026',
        type: SriDocumentType::CreditNote->value,
        sequential: '000000010',
    );

    $report = issuedBranchHeader()."\n".issuedBranchRow($key, [
        5 => '92233720368547758.07',
        6 => '0.01',
        7 => '',
    ])."\n";

    $batch = issuedBranchParse($report, [$key], type: SriDocumentType::CreditNote);

    expect($batch->rows)->toBe([])
        ->and($batch->invalidRows[0])->toContain('Importe fuera del rango permitido');
});
