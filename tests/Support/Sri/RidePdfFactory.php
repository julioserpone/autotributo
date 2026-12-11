<?php

declare(strict_types=1);

namespace Tests\Support\Sri;

final class RidePdfFactory
{
    /**
     * @return list<array{0: float, 1: float, 2: string}>
     */
    private static function retentionRideTexts(string $accessKey): array
    {
        return [
            [100, 740, 'CLAVE DE ACCESO'],
            [100, 725, $accessKey],
            [277, 355, 'Base Imponible para'],
            [291, 345, 'la Retencion'],
            [374, 350, 'Impuesto'],
            [438, 355, 'Porcentaje'],
            [439, 345, 'Retencion'],
            [508, 350, 'valorRetenido'],
            [22, 311.58, 'FACTURA'],
            [91, 315.65, '001-001-'],
            [91, 307.5, '000000013'],
            [148, 311.58, '04/11/2026'],
            [227, 311.58, '2026'],
            [300.77, 323.73, '893,65'],
            [368, 328.39, 'Impuesto a la'],
            [368, 319.07, 'Renta'],
            [449.72, 323.73, '2'],
            [524.49, 323.73, '17,87'],
            [300.77, 298.73, '134,05'],
            [368, 298.73, 'IVA'],
            [447.49, 298.73, '30'],
            [524.49, 298.73, '40,22'],
        ];
    }

    public static function twoTaxTypes(string $accessKey): string
    {
        return self::fromTexts(self::retentionRideTexts($accessKey));
    }

    /**
     * Construye un PDF con un flujo de texto posicionado cualquiera.
     *
     * @param  list<array{0: float|int, 1: float|int, 2: string}>  $texts
     */
    public static function fromTexts(array $texts): string
    {
        $stream = '';

        foreach ($texts as [$x, $y, $text]) {
            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
            $stream .= sprintf(
                "BT /F1 9 Tf 1 0 0 1 %s %s Tm (%s) Tj ET\n",
                $x,
                $y,
                $escaped,
            );
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 800] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            5 => '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "{$number} 0 obj\n{$object}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";

        for ($number = 1; $number <= 5; $number++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }

        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
    }
}
