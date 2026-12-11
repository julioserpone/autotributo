<?php

declare(strict_types=1);

use App\Domain\Sri\Exceptions\SriRideRetentionParsingException;
use App\Domain\Sri\Parsers\SriRideRetentionParser;
use Tests\Support\Sri\AccessKeyFactory;
use Tests\Support\Sri\RidePdfFactory;

/**
 * @return list<array{0: float|int, 1: float|int, 2: string}>
 */
function rideBranchLabels(string $key): array
{
    return [
        [100, 740, 'CLAVE DE ACCESO'],
        [100, 725, $key],
        [277, 355, 'Base Imponible'],
        [438, 355, 'Porcentaje'],
        [508, 350, 'valorRetenido'],
    ];
}

/**
 * @param  list<array{0: float|int, 1: float|int, 2: string}>  $extra
 */
function rideBranchPdf(string $key, array $rows = [], array $extra = []): string
{
    return RidePdfFactory::fromTexts([...rideBranchLabels($key), ...$rows, ...$extra]);
}

/**
 * @return list<array{0: float|int, 1: float|int, 2: string}>
 */
function rideBranchRow(
    float $y,
    string $label = 'Impuesto a la Renta',
    string $base = '100.00',
    string $rate = '2',
    string $amount = '2.00',
): array {
    return [
        [368, $y, $label],
        [300.77, $y, $base],
        [449.72, $y, $rate],
        [524.49, $y, $amount],
    ];
}

/**
 * @return list<array{0: float|int, 1: float|int, 2: string}>
 */
function rideBranchSupport(float $y, string $type, string $number, ?string $date): array
{
    $fragments = [
        [20, $y, $type],
        [91, $y, $number],
    ];

    if ($date !== null) {
        $fragments[] = [150, $y, $date];
    }

    return $fragments;
}

it('lanza cuando el contenido no es un PDF legible', function (): void {
    $key = AccessKeyFactory::make(type: '07');

    expect(fn () => app(SriRideRetentionParser::class)->parse("basura \x00\x01", $key))
        ->toThrow(SriRideRetentionParsingException::class, 'No se pudo leer el PDF');
});

it('lanza cuando la clave del RIDE no coincide', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $other = AccessKeyFactory::make(type: '07', sequential: '000000099');

    expect(fn () => app(SriRideRetentionParser::class)->parse(RidePdfFactory::twoTaxTypes($key), $other))
        ->toThrow(SriRideRetentionParsingException::class, 'no coincide con el comprobante');
});

it('lanza cuando falta la tabla de retenciones esperada', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $pdf = RidePdfFactory::fromTexts([[100, 725, $key]]);

    expect(fn () => app(SriRideRetentionParser::class)->parse($pdf, $key))
        ->toThrow(SriRideRetentionParsingException::class, 'no contiene la tabla de retenciones');
});

it('lanza cuando falta un importe de la fila de retención', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $pdf = rideBranchPdf($key, [
        [368, 300, 'Impuesto a la Renta'],
        [300.77, 300, '100.00'],
        [449.72, 300, '2'],
    ]);

    expect(fn () => app(SriRideRetentionParser::class)->parse($pdf, $key))
        ->toThrow(SriRideRetentionParsingException::class, 'Faltan importes');
});

it('lanza cuando el RIDE no tiene líneas reconocibles', function (): void {
    $key = AccessKeyFactory::make(type: '07');

    expect(fn () => app(SriRideRetentionParser::class)->parse(rideBranchPdf($key), $key))
        ->toThrow(SriRideRetentionParsingException::class, 'no contiene líneas de retención');
});

it('reconoce IR directo, la palabra renta suelta y una tarifa decimal', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $pdf = rideBranchPdf($key, [
        ...rideBranchRow(300, 'Impuesto a la Renta', '100.00', '2', '2.00'),
        ...rideBranchRow(280, 'renta', '50.00', '1.5', '0.75'),
    ]);

    $retentions = app(SriRideRetentionParser::class)->parse($pdf, $key);

    expect($retentions)->toHaveCount(2)
        ->and($retentions[0]->taxType)->toBe('IR')
        ->and($retentions[0]->rate)->toBe('2')
        ->and($retentions[1]->rate)->toBe('1.5')
        ->and($retentions[1]->baseCents)->toBe(5_000);
});

it('reconoce todos los tipos de comprobante de sustento y formatea el número', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $types = [
        'FACTURA' => '01',
        'Nota de venta' => '02',
        'Liquidación de compra' => '03',
        'Nota de crédito' => '04',
        'Nota de débito' => '05',
        'Guía de remisión' => '06',
        'Comprobante de retención' => '07',
    ];

    $rows = [];
    $y = 300.0;

    foreach ($types as $label => $expected) {
        $rows = [
            ...$rows,
            ...rideBranchRow($y),
            ...rideBranchSupport($y, $label, '001001000000013', '04/11/2026'),
        ];
        $y -= 20;
    }

    $retentions = app(SriRideRetentionParser::class)->parse(rideBranchPdf($key, $rows), $key);

    expect(array_map(static fn ($retention): string => $retention->supportDocumentType, $retentions))
        ->toBe(array_values($types))
        ->and($retentions[0]->supportDocumentNumber)->toBe('001-001-000000013')
        ->and($retentions[0]->supportDocumentDate)->toBe('2026-11-04');
});

it('deja vacíos el número y la fecha cuando no alcanzan el formato esperado', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $rows = [
        ...rideBranchRow(300),
        ...rideBranchSupport(300, 'Factura', '123', null),
    ];

    $retentions = app(SriRideRetentionParser::class)->parse(rideBranchPdf($key, $rows), $key);

    expect($retentions[0]->supportDocumentNumber)->toBe('')
        ->and($retentions[0]->supportDocumentDate)->toBe('');
});

it('rechaza importes y tarifas con formato inválido', function (): void {
    $key = AccessKeyFactory::make(type: '07');

    $invalidAmount = rideBranchPdf($key, rideBranchRow(300, 'Impuesto a la Renta', '1.2.3'));
    expect(fn () => app(SriRideRetentionParser::class)->parse($invalidAmount, $key))
        ->toThrow(SriRideRetentionParsingException::class, 'importe de retención inválido');

    $outOfRange = rideBranchPdf($key, rideBranchRow(300, 'Impuesto a la Renta', '99999999999999999999'));
    expect(fn () => app(SriRideRetentionParser::class)->parse($outOfRange, $key))
        ->toThrow(SriRideRetentionParsingException::class, 'importe fuera del rango');

    $invalidRate = rideBranchPdf($key, rideBranchRow(300, 'Impuesto a la Renta', '100.00', '2.2.2'));
    expect(fn () => app(SriRideRetentionParser::class)->parse($invalidRate, $key))
        ->toThrow(SriRideRetentionParsingException::class, 'tarifa de retención inválida');
});

it('normaliza importes con separadores europeos y anglosajones', function (): void {
    $key = AccessKeyFactory::make(type: '07');
    $pdf = rideBranchPdf($key, [
        ...rideBranchRow(300, 'Impuesto a la Renta', '1.234,56', '2', '24,69'),
        ...rideBranchRow(280, 'IVA', '1,234.56', '30', '370,37'),
    ]);

    $retentions = app(SriRideRetentionParser::class)->parse($pdf, $key);

    expect($retentions[0]->baseCents)->toBe(12_345_600)
        ->and($retentions[0]->amountCents)->toBe(2_469)
        ->and($retentions[1]->baseCents)->toBe(123_456)
        ->and($retentions[1]->amountCents)->toBe(37_037);
});
