<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Catalogs;

use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionRateKind;

/**
 * Interpreta la celda de porcentaje de la tabla oficial del SRI.
 *
 * La tabla oficial mezcla tarifas numéricas con expresiones por caso
 * («25 o 37», «3, 5, 8, 10, 15, 25, 37 (solo CDI con China)»,
 * «0 al 37», «2/mil»). Este parser normaliza ambos a un
 * `RetentionTableRow` sin inventar una tarifa donde no la hay.
 */
final readonly class RetentionRateExpressionParser
{
    /**
     * @return array{rate: string|null, kind: RetentionRateKind, expression: ?string, options: list<array{rate: string|null, condition_key: ?string, condition_label: ?string}>}
     */
    public function parse(mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return ['rate' => null, 'kind' => RetentionRateKind::None, 'expression' => null, 'options' => []];
        }

        if (is_int($value) || is_float($value)) {
            return ['rate' => $this->formatNumber($value), 'kind' => RetentionRateKind::Fixed, 'expression' => null, 'options' => []];
        }

        $text = trim((string) $value);

        if (is_numeric(str_replace(',', '.', $text))) {
            return ['rate' => $this->formatNumber((float) str_replace(',', '.', $text)), 'kind' => RetentionRateKind::Fixed, 'expression' => null, 'options' => []];
        }

        // «N/mil» → N / 10 por ciento.
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*\/\s*mil$/i', $text, $matches)) {
            $rate = ((float) str_replace(',', '.', $matches[1])) / 10;

            return ['rate' => $this->formatNumber($rate), 'kind' => RetentionRateKind::Fixed, 'expression' => $text, 'options' => []];
        }

        $options = $this->extractOptions($text);

        return [
            'rate' => null,
            'kind' => RetentionRateKind::Conditional,
            'expression' => $text,
            'options' => $options,
        ];
    }

    /**
     * Convierte un valor ya parseado en una fila lista para persistir.
     */
    public function toRow(
        string $code,
        string $label,
        mixed $rawRate,
        ?string $form103Field = null,
        bool $changed = false,
        ?string $legalBasis = null,
    ): RetentionTableRow {
        $parsed = $this->parse($rawRate);

        return new RetentionTableRow(
            code: $code,
            label: $label,
            form103Field: $form103Field,
            rate: $parsed['rate'],
            kind: $parsed['kind'],
            rateExpression: $parsed['expression'],
            changedInPublication: $changed,
            legalBasis: $legalBasis,
            options: $parsed['options'],
        );
    }

    /**
     * @return list<array{rate: string|null, condition_key: ?string, condition_label: ?string}>
     */
    private function extractOptions(string $text): array
    {
        $conditionLabel = null;

        if (preg_match('/\(([^)]+)\)/', $text, $paren)) {
            $conditionLabel = trim($paren[1]);
        }

        $clean = preg_replace('/\([^)]*\)/', '', $text) ?? $text;
        $clean = str_replace([' o ', ' Ó ', 'Ó'], [',', ',', ','], $clean);

        $tokens = preg_split('/[,;\/]/', $clean) ?: [];
        $options = [];
        $seen = [];

        foreach ($tokens as $token) {
            $token = trim($token);

            if ($token === '') {
                continue;
            }

            if (preg_match('/^(\d+(?:[.,]\d+)?)\s*[-–a]\s*(\d+(?:[.,]\d+)?)$/u', $token, $range)) {
                $key = 'range:'.$range[1].'-'.$range[2];

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $options[] = [
                    'rate' => null,
                    'condition_key' => 'range',
                    'condition_label' => sprintf('entre %s y %s', $range[1], $range[2]),
                ];

                continue;
            }

            if (preg_match('/^(\d+(?:[.,]\d+)?)$/', $token, $number)) {
                $rate = (string) ((float) str_replace(',', '.', $number[1]));

                if (isset($seen['rate:'.$rate])) {
                    continue;
                }

                $seen['rate:'.$rate] = true;
                $options[] = [
                    'rate' => $rate,
                    'condition_key' => $conditionLabel !== null ? 'cdi' : 'default',
                    'condition_label' => $conditionLabel,
                ];
            }
        }

        if ($options === []) {
            $options[] = [
                'rate' => null,
                'condition_key' => 'default',
                'condition_label' => $conditionLabel,
            ];
        }

        return $options;
    }

    private function formatNumber(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
    }
}
