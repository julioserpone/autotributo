<?php

declare(strict_types=1);

use App\Domain\Fiscal\Catalogs\CsvCatalogReader;

function csvCatalogReader(): CsvCatalogReader
{
    return new CsvCatalogReader;
}

it('rechaza un CSV sin filas útiles', function (): void {
    expect(fn () => csvCatalogReader()->read("\n  \n"))
        ->toThrow(RuntimeException::class, 'El CSV está vacío.');
});

it('rechaza un CSV sin separador reconocible', function (): void {
    expect(fn () => csvCatalogReader()->read("code|rate\nIVA|15\n"))
        ->toThrow(RuntimeException::class, 'No se reconoce el separador');
});

it('rechaza una fila con un número de columnas distinto a la cabecera', function (): void {
    expect(fn () => csvCatalogReader()->read("code;rate\nIVA;15;extra\n"))
        ->toThrow(RuntimeException::class, 'La fila 2 tiene 3 columnas y la cabecera 2.');
});

it('rechaza una cabecera con una columna sin nombre', function (): void {
    expect(fn () => csvCatalogReader()->read("code;;rate\nIVA;x;15\n"))
        ->toThrow(RuntimeException::class, 'columna sin nombre');
});

it('normaliza cabeceras y convierte celdas vacías en null', function (): void {
    $rows = csvCatalogReader()->read("\xEF\xBB\xBFCódigo;IVA Porcentaje;Descripción\n"
        ."IVA;4;\n");

    expect($rows)->toBe([[
        'codigo' => 'IVA',
        'iva_porcentaje' => '4',
        'descripcion' => null,
    ]]);
});
