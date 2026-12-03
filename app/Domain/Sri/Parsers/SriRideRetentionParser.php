<?php

declare(strict_types=1);

namespace App\Domain\Sri\Parsers;

use App\Domain\Sri\Data\SriRetentionData;
use App\Domain\Sri\Exceptions\SriRideRetentionParsingException;
use DateTimeImmutable;
use Smalot\PdfParser\Parser;
use Throwable;

final class SriRideRetentionParser
{
    /**
     * @return list<SriRetentionData>
     */
    public function parse(string $contents, string $accessKey): array
    {
        try {
            $document = (new Parser)->parseContent($contents);
        } catch (Throwable $exception) {
            throw new SriRideRetentionParsingException(
                'No se pudo leer el PDF del comprobante de retención.',
                previous: $exception,
            );
        }

        $text = $document->getText();
        $digits = (string) preg_replace('/\D+/', '', $text);

        if (preg_match('/^\d{49}$/', $accessKey) !== 1 || ! str_contains($digits, $accessKey)) {
            throw new SriRideRetentionParsingException('La clave del RIDE no coincide con el comprobante.');
        }

        $normalizedText = mb_strtolower($text);

        foreach (['base imponible', 'porcentaje', 'valorretenido'] as $label) {
            if (! str_contains($normalizedText, $label)) {
                throw new SriRideRetentionParsingException('El PDF no contiene la tabla de retenciones esperada.');
            }
        }

        $retentions = [];

        foreach ($document->getPages() as $page) {
            $fragments = $this->fragments($page->getDataTm());
            $supportDocuments = $this->supportDocuments($fragments);

            foreach ($this->taxRows($fragments) as $taxRow) {
                $base = $this->nearestValue($fragments, 260, 345, $taxRow['y']);
                $rate = $this->nearestValue($fragments, 420, 505, $taxRow['y']);
                $amount = $this->nearestValue($fragments, 505, 600, $taxRow['y']);

                if ($base === null || $rate === null || $amount === null) {
                    throw new SriRideRetentionParsingException('Faltan importes en la tabla de retenciones del RIDE.');
                }

                $supportDocument = $this->nearestSupportDocument($supportDocuments, $taxRow['y']);
                $retentions[] = new SriRetentionData(
                    taxType: $taxRow['tax_type'],
                    retentionCode: null,
                    baseCents: $this->moneyCents($base),
                    rate: $this->rate($rate),
                    amountCents: $this->moneyCents($amount),
                    supportDocumentType: $supportDocument['type'] ?? '',
                    supportDocumentNumber: $supportDocument['number'] ?? '',
                    supportDocumentDate: $supportDocument['date'] ?? '',
                );
            }
        }

        if ($retentions === []) {
            throw new SriRideRetentionParsingException('El RIDE no contiene líneas de retención reconocibles.');
        }

        return $retentions;
    }

    /**
     * @param  array<array<mixed>>  $data
     * @return list<array{x: float, y: float, text: string}>
     */
    private function fragments(array $data): array
    {
        $fragments = [];

        foreach ($data as $item) {
            $matrix = $item[0] ?? null;
            $text = $item[1] ?? null;

            if (! is_array($matrix) || ! is_string($text)
                || ! isset($matrix[4], $matrix[5])
                || ! is_numeric($matrix[4]) || ! is_numeric($matrix[5])) {
                continue;
            }

            $text = trim((string) preg_replace('/\s+/u', ' ', $text));

            if ($text === '') {
                continue;
            }

            $fragments[] = [
                'x' => (float) $matrix[4],
                'y' => (float) $matrix[5],
                'text' => $text,
            ];
        }

        return $fragments;
    }

    /**
     * @param  list<array{x: float, y: float, text: string}>  $fragments
     * @return list<array{tax_type: string, y: float}>
     */
    private function taxRows(array $fragments): array
    {
        $rows = [];
        $used = [];

        foreach ($fragments as $index => $fragment) {
            if ($fragment['x'] < 345 || $fragment['x'] >= 425) {
                continue;
            }

            $text = mb_strtolower($fragment['text']);

            if (str_contains($text, 'impuesto a la renta')) {
                $rows[] = ['tax_type' => 'IR', 'y' => $fragment['y']];
                $used[$index] = true;

                continue;
            }

            if (str_contains($text, 'impuesto a la')) {
                foreach ($fragments as $nextIndex => $next) {
                    if ($nextIndex === $index || $next['x'] < 345 || $next['x'] >= 425
                        || abs($next['y'] - $fragment['y']) > 15
                        || ! str_contains(mb_strtolower($next['text']), 'renta')) {
                        continue;
                    }

                    $rows[] = ['tax_type' => 'IR', 'y' => ($fragment['y'] + $next['y']) / 2];
                    $used[$index] = true;
                    $used[$nextIndex] = true;

                    break;
                }
            }

            if (preg_match('/\biva\b|impuesto al valor agregado/u', $text) === 1) {
                $rows[] = ['tax_type' => 'IVA', 'y' => $fragment['y']];
                $used[$index] = true;
            }
        }

        foreach ($fragments as $index => $fragment) {
            if (isset($used[$index]) || $fragment['x'] < 345 || $fragment['x'] >= 425) {
                continue;
            }

            if (preg_match('/^renta$/u', mb_strtolower(trim($fragment['text'])))) {
                $rows[] = ['tax_type' => 'IR', 'y' => $fragment['y']];
            }
        }

        return $rows;
    }

    /**
     * @param  list<array{x: float, y: float, text: string}>  $fragments
     */
    private function nearestValue(array $fragments, float $minX, float $maxX, float $y): ?string
    {
        $nearest = null;
        $distance = 8.0;

        foreach ($fragments as $fragment) {
            $currentDistance = abs($fragment['y'] - $y);

            if ($fragment['x'] < $minX || $fragment['x'] >= $maxX
                || $currentDistance > $distance
                || preg_match('/\d/u', $fragment['text']) !== 1) {
                continue;
            }

            $nearest = $fragment['text'];
            $distance = $currentDistance;
        }

        return $nearest;
    }

    /**
     * @param  list<array{x: float, y: float, text: string}>  $fragments
     * @return list<array{y: float, type: string, number: string, date: string}>
     */
    private function supportDocuments(array $fragments): array
    {
        $documents = [];

        foreach ($fragments as $fragment) {
            if ($fragment['x'] >= 80 || ($type = $this->supportDocumentType($fragment['text'])) === null) {
                continue;
            }

            $nearby = array_values(array_filter(
                $fragments,
                static fn (array $candidate): bool => abs($candidate['y'] - $fragment['y']) <= 8,
            ));
            $numberParts = [];
            $date = '';

            foreach ($nearby as $candidate) {
                if ($candidate['x'] >= 80 && $candidate['x'] < 140) {
                    $digits = (string) preg_replace('/\D+/', '', $candidate['text']);

                    if ($digits !== '') {
                        $numberParts[] = $digits;
                    }
                }

                if ($candidate['x'] >= 130 && $candidate['x'] < 200
                    && preg_match('/\b\d{2}\/\d{2}\/\d{4}\b/', $candidate['text'], $matches) === 1) {
                    $date = $matches[0];
                }
            }

            $numberDigits = implode('', $numberParts);
            $number = strlen($numberDigits) === 15
                ? substr($numberDigits, 0, 3).'-'.substr($numberDigits, 3, 3).'-'.substr($numberDigits, 6, 9)
                : '';

            $documents[] = [
                'y' => $fragment['y'],
                'type' => $type,
                'number' => $number,
                'date' => $this->date($date),
            ];
        }

        return $documents;
    }

    private function supportDocumentType(string $value): ?string
    {
        $value = mb_strtolower($value);

        return match (true) {
            str_contains($value, 'factura') => '01',
            str_contains($value, 'nota de venta') => '02',
            str_contains($value, 'liquidacion de compra'), str_contains($value, 'liquidación de compra') => '03',
            str_contains($value, 'nota de credito'), str_contains($value, 'nota de crédito') => '04',
            str_contains($value, 'nota de debito'), str_contains($value, 'nota de débito') => '05',
            str_contains($value, 'guia de remision'), str_contains($value, 'guía de remisión') => '06',
            str_contains($value, 'comprobante de retencion'), str_contains($value, 'comprobante de retención') => '07',
            default => null,
        };
    }

    /**
     * @param  list<array{y: float, type: string, number: string, date: string}>  $documents
     * @return array{y: float, type: string, number: string, date: string}|null
     */
    private function nearestSupportDocument(array $documents, float $y): ?array
    {
        $nearest = null;
        $distance = 20.0;

        foreach ($documents as $document) {
            $currentDistance = abs($document['y'] - $y);

            if ($currentDistance <= $distance) {
                $nearest = $document;
                $distance = $currentDistance;
            }
        }

        return $nearest;
    }

    private function date(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $date = DateTimeImmutable::createFromFormat('!d/m/Y', $value);

        return $date !== false && $date->format('d/m/Y') === $value
            ? $date->format('Y-m-d')
            : '';
    }

    private function moneyCents(string $value): int
    {
        $normalized = $this->normalizeNumber($value);

        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $normalized, $matches) !== 1) {
            throw new SriRideRetentionParsingException('El PDF contiene un importe de retención inválido.');
        }

        $whole = (int) $matches[2];
        $cents = (int) str_pad($matches[3] ?? '', 2, '0');

        if ($whole > intdiv(PHP_INT_MAX - $cents, 100)) {
            throw new SriRideRetentionParsingException('El PDF contiene un importe fuera del rango permitido.');
        }

        $amount = $whole * 100 + $cents;

        return $matches[1] === '-' ? -$amount : $amount;
    }

    private function rate(string $value): string
    {
        $normalized = $this->normalizeNumber(str_replace('%', '', $value));

        if (preg_match('/^\d+(?:\.\d{1,6})?$/', $normalized) !== 1) {
            throw new SriRideRetentionParsingException('El PDF contiene una tarifa de retención inválida.');
        }

        if (! str_contains($normalized, '.')) {
            return $normalized;
        }

        return rtrim(rtrim($normalized, '0'), '.');
    }

    private function normalizeNumber(string $value): string
    {
        $value = (string) preg_replace('/(?:USD|\$|%|\s)/iu', '', trim($value));
        $value = (string) preg_replace('/[^\d.,+-]/u', '', $value);
        $lastComma = strrpos($value, ',');
        $lastDot = strrpos($value, '.');

        if ($lastComma !== false && $lastDot !== false) {
            $value = $lastComma > $lastDot
                ? str_replace('.', '', str_replace(',', '.', $value))
                : str_replace(',', '', $value);
        } elseif ($lastComma !== false) {
            $value = str_replace(',', '.', $value);
        }

        return $value;
    }
}
