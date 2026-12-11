<?php

declare(strict_types=1);

namespace App\Domain\Sri\Parsers;

use App\Domain\Sri\Data\SriAccessKey;
use App\Domain\Sri\Data\SriIssuedPeriodBatch;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class SriIssuedReportParser
{
    private const CORE_COLUMNS = [
        'COMPROBANTE',
        'SERIE_COMPROBANTE',
        'CLAVE_ACCESO',
        'FECHA_AUTORIZACION',
        'FECHA_EMISION',
    ];

    private const AMOUNT_COLUMNS = [
        'VALOR_SIN_IMPUESTOS',
        'IVA',
        'IMPORTE_TOTAL',
    ];

    /**
     * @param  list<string>  $listedKeys
     * @param  array<string, string>  $ridePaths
     */
    public function parse(
        string $contents,
        string $period,
        string $companyRuc,
        SriDocumentType $type,
        SriIssuedStatus $status,
        array $listedKeys,
        array $ridePaths = [],
    ): SriIssuedPeriodBatch {
        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        $headerLine = array_shift($lines);

        if (! is_string($headerLine)) {
            throw new InvalidArgumentException('El reporte emitido está vacío.');
        }

        $header = array_map(
            static fn (?string $column): string => strtoupper(trim($column ?? '')),
            str_getcsv(ltrim($headerLine, "\xEF\xBB\xBF"), "\t", '"', '\\'),
        );
        $columnIndexes = [];
        $optionalColumns = match ($type) {
            SriDocumentType::CreditNote => ['IMPORTE_TOTAL'],
            SriDocumentType::Withholding => self::AMOUNT_COLUMNS,
            default => [],
        };

        foreach ([...self::CORE_COLUMNS, ...self::AMOUNT_COLUMNS] as $column) {
            $index = array_search($column, $header, true);

            if ($index === false && ! in_array($column, $optionalColumns, true)) {
                throw new InvalidArgumentException("El reporte emitido no contiene la columna {$column}.");
            }

            if ($index !== false) {
                $columnIndexes[$column] = $index;
            }
        }

        $listed = array_values(array_unique(array_filter(
            array_map(static fn (string $key): string => trim($key), $listedKeys),
            static fn (string $key): bool => $key !== '',
        )));
        $listedSet = array_fill_keys($listed, true);
        $seen = [];
        $rows = [];
        $unlisted = [];
        $invalid = [];
        $duplicates = [];

        foreach ($lines as $lineNumber => $line) {
            if (trim($line) === '') {
                continue;
            }

            $fields = str_getcsv($line, "\t", '"', '\\');

            $missingRequiredField = count($fields) > count($header);

            foreach ($columnIndexes as $name => $index) {
                if ($index >= count($fields) && ! in_array($name, $optionalColumns, true)) {
                    $missingRequiredField = true;
                }
            }

            if ($missingRequiredField) {
                $invalid[] = 'Fila '.($lineNumber + 2).': número de columnas inválido.';

                continue;
            }

            /** @var array<string, string> $data */
            $data = [];

            foreach ($columnIndexes as $name => $index) {
                $data[$name] = trim((string) ($fields[$index] ?? ''));
            }

            try {
                $key = new SriAccessKey($data['CLAVE_ACCESO']);

                if ($key->documentType !== $type || $key->period() !== $period || $key->issuerRuc !== $companyRuc) {
                    throw new InvalidArgumentException('La clave no corresponde al RUC, tipo o período del reporte.');
                }

                $issueDate = $this->date($data['FECHA_EMISION'], 'fecha de emisión');

                if ($issueDate->format('Y-m-d') !== $key->issuedAt->format('Y-m-d')) {
                    throw new InvalidArgumentException('La fecha de emisión no coincide con la clave de acceso.');
                }

                $expectedNumber = implode('-', [$key->establishment, $key->emissionPoint, $key->sequential]);

                if ($data['SERIE_COMPROBANTE'] !== $expectedNumber) {
                    throw new InvalidArgumentException('La serie del reporte no coincide con la clave de acceso.');
                }

                if (isset($seen[$key->value])) {
                    $duplicates[] = $key->value;

                    continue;
                }

                $seen[$key->value] = true;

                if (! isset($listedSet[$key->value])) {
                    $unlisted[] = $key->value;

                    continue;
                }

                $authorizationDate = $data['FECHA_AUTORIZACION'] === ''
                    ? null
                    : $this->date($data['FECHA_AUTORIZACION'], 'fecha de autorización')->format('Y-m-d\TH:i:sP');
                $amountValues = array_map(
                    static fn (string $column): string => $data[$column] ?? '',
                    self::AMOUNT_COLUMNS,
                );
                $amountsAreBlank = count(array_filter($amountValues, static fn (string $value): bool => $value !== '')) === 0;

                if ($type === SriDocumentType::Withholding && $amountsAreBlank) {
                    $subtotalCents = 0;
                    $taxCents = 0;
                    $totalCents = 0;
                } else {
                    $subtotalCents = $this->moneyCents($data['VALOR_SIN_IMPUESTOS']);
                    $taxCents = $this->moneyCents($data['IVA']);
                    $totalValue = $data['IMPORTE_TOTAL'] ?? '';
                    $totalCents = $type === SriDocumentType::CreditNote && $totalValue === ''
                        ? $this->addCents($subtotalCents, $taxCents)
                        : $this->moneyCents($totalValue);
                }

                $rows[] = new SriIssuedReportRow(
                    accessKey: $key->value,
                    documentType: $key->documentType,
                    status: $status,
                    issueDate: $issueDate->format('Y-m-d'),
                    authorizationDate: $authorizationDate,
                    environment: $key->environment,
                    establishment: $key->establishment,
                    emissionPoint: $key->emissionPoint,
                    sequential: $key->sequential,
                    subtotalCents: $subtotalCents,
                    taxCents: $taxCents,
                    totalCents: $totalCents,
                    ridePath: $ridePaths[$key->value] ?? null,
                    reportData: $data,
                );
            } catch (InvalidArgumentException $exception) {
                $invalid[] = 'Fila '.($lineNumber + 2).': '.$exception->getMessage();
            }
        }

        $missing = array_values(array_diff($listed, array_keys($seen)));

        return new SriIssuedPeriodBatch(
            period: $period,
            documentType: $type,
            status: $status,
            rows: $rows,
            missingAccessKeys: $missing,
            unlistedAccessKeys: $unlisted,
            invalidRows: [...$invalid, ...array_map(
                static fn (string $key): string => "Clave duplicada en el reporte: {$key}.",
                $duplicates,
            )],
        );
    }

    private function date(string $value, string $label): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(
            '!d/m/Y H:i:s',
            $value,
            new DateTimeZone('America/Guayaquil'),
        );

        if ($date === false || $date->format('d/m/Y H:i:s') !== $value) {
            throw new InvalidArgumentException("{$label} inválida: {$value}.");
        }

        return $date;
    }

    private function moneyCents(string $value): int
    {
        $originalValue = $value;

        if (str_starts_with($value, '-.')) {
            $value = '-0'.substr($value, 1);
        } elseif (str_starts_with($value, '.')) {
            $value = '0'.$value;
        }

        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $value, $matches) !== 1) {
            throw new InvalidArgumentException("Importe inválido en el reporte: {$originalValue}.");
        }

        $whole = (int) $matches[2];
        $cents = (int) str_pad($matches[3] ?? '', 2, '0');

        if ($whole > intdiv(PHP_INT_MAX - $cents, 100)) {
            throw new InvalidArgumentException('Importe fuera del rango permitido.');
        }

        $amount = $whole * 100 + $cents;

        return $matches[1] === '-' ? -$amount : $amount;
    }

    private function addCents(int $left, int $right): int
    {
        if (($right > 0 && $left > PHP_INT_MAX - $right)
            || ($right < 0 && $left < PHP_INT_MIN - $right)) {
            throw new InvalidArgumentException('Importe fuera del rango permitido.');
        }

        return $left + $right;
    }
}
