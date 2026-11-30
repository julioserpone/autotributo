<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Catalogs;

use App\Domain\Fiscal\Data\RetentionTableRow;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lee una tabla de retenciones del SRI en formato `.xls` o `.xlsx`.
 *
 * La cabecera se detecta por nombre («Código del Anexo») y no por posición,
 * porque el SRI no mantiene fijo el orden de las columnas entre publicaciones.
 * Las celdas en rojo se marcan como «ajustado en esta publicación».
 */
final readonly class RetentionSpreadsheetReader
{
    public function __construct(private RetentionRateExpressionParser $parser) {}

    /**
     * @return array{effective_from: ?CarbonImmutable, rows: list<RetentionTableRow>, notes: string, sheet: string, sheets: list<string>}
     */
    public function read(string $path, ?string $sheetName = null): array
    {
        $spreadsheet = IOFactory::load($path);

        $sheetNames = $spreadsheet->getSheetNames();

        if ($sheetName !== null && in_array($sheetName, $sheetNames, true)) {
            $sheet = $spreadsheet->getSheetByName($sheetName);
        } else {
            $sheet = $spreadsheet->getSheet(0);
        }

        if (! $sheet instanceof Worksheet) {
            throw new \RuntimeException('No se pudo abrir la hoja seleccionada.');
        }

        $spreadsheet->setActiveSheetIndex($spreadsheet->getIndex($sheet));

        $effectiveFrom = $this->detectEffectiveFrom($spreadsheet);
        $headerRow = $this->findHeaderRow($sheet);

        if ($headerRow === null) {
            throw new \RuntimeException('No se encontró la cabecera «Código del Anexo» en el archivo.');
        }

        $columns = $this->mapColumns($sheet, $headerRow);
        $rows = [];
        $notes = [];
        $highestRow = $sheet->getHighestRow();

        for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
            $code = (string) preg_replace('/\s+/', '', trim((string) $this->cell($sheet, $columns['code'], $row)));

            if ($code === '') {
                $concept = trim((string) $this->cell($sheet, $columns['concept'] ?? $columns['code'], $row));

                if ($concept !== '') {
                    $notes[] = $concept;
                }

                continue;
            }

            $concept = trim((string) $this->cell($sheet, $columns['concept'], $row));
            $rawRate = $this->cell($sheet, $columns['rate'], $row);
            $formField = $columns['form_field'] !== null
                ? trim((string) $this->cell($sheet, $columns['form_field'], $row))
                : null;

            $red = $this->isRed($sheet->getCell($this->columnLetter($columns['rate']).$row));

            $rows[] = $this->parser->toRow(
                code: $code,
                label: $concept !== '' ? $concept : $code,
                rawRate: $rawRate,
                form103Field: $formField === '' ? null : $formField,
                changed: $red,
            );
        }

        return [
            'effective_from' => $effectiveFrom,
            'rows' => $rows,
            'notes' => implode("\n", $notes),
            'sheet' => $sheet->getTitle(),
            'sheets' => array_values($sheetNames),
        ];
    }

    private function detectEffectiveFrom(Spreadsheet $spreadsheet): ?CarbonImmutable
    {
        $months = [
            'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4,
            'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8,
            'septiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
        ];

        $rows = $spreadsheet->getActiveSheet()->toArray();
        $limit = min(6, count($rows));
        for ($i = 0; $i < $limit; $i++) {
            foreach ([$rows[$i]] as $row) {
                foreach ($row as $cell) {
                    if (! is_string($cell)) {
                        continue;
                    }

                    if (preg_match('/DESDE\s+([A-Za-záéíóúñ]+)\s+(\d{4})/iu', $cell, $matches)) {
                        $monthName = mb_strtolower(trim($matches[1]));
                        $year = (int) $matches[2];

                        if (isset($months[$monthName])) {
                            return CarbonImmutable::create($year, $months[$monthName], 1);
                        }
                    }
                }
            }
        }

        return null;
    }

    private function findHeaderRow(Worksheet $sheet): ?int
    {
        $highestRow = min($sheet->getHighestRow(), 12);

        for ($row = 1; $row <= $highestRow; $row++) {
            $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestColumn());
            for ($col = 1; $col <= $highestColumn; $col++) {
                $value = (string) $sheet->getCell(Coordinate::stringFromColumnIndex($col).$row)->getValue();

                if (str_contains($this->normalize($value), 'codigodelanexo')) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * @return array{code: int, concept: int, rate: int, form_field: int|null}
     */
    private function mapColumns(Worksheet $sheet, int $headerRow): array
    {
        $map = ['code' => null, 'concept' => null, 'rate' => null, 'form_field' => null];

        $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        for ($col = 1; $col <= $highestColumn; $col++) {
            $header = $this->normalize((string) $sheet->getCell(Coordinate::stringFromColumnIndex($col).$headerRow)->getValue());

            if (str_contains($header, 'codigodelanexo')) {
                $map['code'] = $col;
            } elseif (str_contains($header, 'detalle') || str_contains($header, 'concepto')) {
                $map['concept'] = $col;
            } elseif (str_contains($header, 'porcentajesvigentes') || str_contains($header, 'porcentaje')) {
                $map['rate'] = $col;
            } elseif (str_contains($header, 'campoformulario103')) {
                $map['form_field'] = $col;
            }
        }

        if ($map['code'] === null || $map['rate'] === null) {
            throw new \RuntimeException('No se pudieron identificar las columnas de código y porcentaje.');
        }

        if ($map['concept'] === null) {
            $map['concept'] = $map['code'];
        }

        return $map;
    }

    private function cell(Worksheet $sheet, ?int $col, int $row): mixed
    {
        if ($col === null) {
            return null;
        }

        return $sheet->getCell(Coordinate::stringFromColumnIndex($col).$row)->getValue();
    }

    private function columnLetter(int $col): string
    {
        return Coordinate::stringFromColumnIndex($col);
    }

    private function isRed(Cell $cell): bool
    {
        try {
            $rgb = $cell->getStyle()->getFont()->getColor()->getRGB();

            return in_array(strtoupper($rgb), ['FF0000', 'FF0000FF'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace([' ', "\n", "\r", "\t", 'á', 'é', 'í', 'ó', 'ú', 'ñ'], ['', '', '', '', 'a', 'e', 'i', 'o', 'u', 'n'], $value);

        return $value;
    }
}
