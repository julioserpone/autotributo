<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Support;

/**
 * Formato de importes del SRI para reportes (`2,096.67`).
 *
 * Opera sobre centavos enteros y evita `float` en la cadena de dinero
 * (ADR-0002): los separadores se insertan por manipulación de texto.
 */
final class FiscalFormat
{
    public static function cents(?int $cents): string
    {
        if ($cents === null) {
            return '—';
        }

        $negative = $cents < 0;
        $absolute = abs($cents);
        $units = intdiv($absolute, 100);
        $decimals = $absolute % 100;
        $unitsText = strrev(implode(',', str_split(strrev((string) $units), 3)));

        return sprintf('%s%s.%02d', $negative ? '-' : '', $unitsText, $decimals);
    }

    /** Convierte centavos a decimal textual (`"2096.67"`) sin pasar por float. */
    public static function decimal(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }

        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($absolute, 100), $absolute % 100);
    }

    /** Porcentaje o factor con el estilo del formulario (`0.900000`, `15.00 %`). */
    public static function rate(?string $rate): string
    {
        if ($rate === null || $rate === '') {
            return '—';
        }

        return $rate;
    }
}
