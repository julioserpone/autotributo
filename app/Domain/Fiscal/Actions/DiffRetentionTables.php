<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;

/**
 * Compara las filas de una tabla candidata contra una tabla de referencia.
 *
 * Devuelve los códigos añadidos, modificados, eliminados y sin cambios, más
 * el detalle de qué cambió en cada código modificado.
 *
 * @return array{added: list<string>, changed: list<array{code: string, label: string, from: array<string, mixed>, to: array<string, mixed>}>, removed: list<string>, unchanged: int}
 */
final readonly class DiffRetentionTables
{
    /**
     * @param  list<RetentionTableRow>  $candidateRows
     * @return array{added: list<string>, changed: list<array{code: string, label: string, from: array<string, mixed>, to: array<string, mixed>}>, removed: list<string>, unchanged: int}
     */
    public function handle(?RetentionRateTable $baseline, array $candidateRows): array
    {
        $baselineByCode = [];

        if ($baseline instanceof RetentionRateTable) {
            foreach ($baseline->rates as $rate) {
                $baselineByCode[$rate->code] = $rate;
            }
        }

        $added = [];
        $changed = [];
        $unchanged = 0;
        $candidateCodes = [];

        foreach ($candidateRows as $row) {
            $candidateCodes[] = $row->code;

            if (! isset($baselineByCode[$row->code])) {
                $added[] = $row->code;

                continue;
            }

            $previous = $baselineByCode[$row->code];

            if ($this->rowDiffers($row, $previous)) {
                $changed[] = [
                    'code' => $row->code,
                    'label' => $row->label,
                    'from' => [
                        'rate' => $previous->rate === null ? null : (string) $previous->rate,
                        'kind' => $previous->rate_kind->value,
                        'expression' => $previous->rate_expression,
                        'label' => $previous->label,
                        'form_103_field' => $previous->form_103_field,
                    ],
                    'to' => [
                        'rate' => $row->rate,
                        'kind' => $row->kind->value,
                        'expression' => $row->rateExpression,
                        'label' => $row->label,
                        'form_103_field' => $row->form103Field,
                    ],
                ];
            } else {
                $unchanged++;
            }
        }

        // `array_keys()` sobre un array indexado por código numérico devuelve ints;
        // el contrato expone códigos como texto («305»), no como números.
        $removed = array_map(
            static fn (int|string $code): string => (string) $code,
            array_values(array_diff(array_keys($baselineByCode), $candidateCodes)),
        );

        return [
            'added' => $added,
            'changed' => $changed,
            'removed' => $removed,
            'unchanged' => $unchanged,
        ];
    }

    private function rowDiffers(RetentionTableRow $row, RetentionRate $previous): bool
    {
        $previousRate = self::normalizeRate($previous->rate);

        return self::normalizeRate($row->rate) !== $previousRate
            || $row->kind->value !== $previous->rate_kind->value
            || $row->rateExpression !== $previous->rate_expression
            || $row->label !== $previous->label
            || $row->form103Field !== $previous->form_103_field;
    }

    /**
     * La base guarda la tarifa como `decimal:6` («10.000000») y la publicación
     * la trae normalizada («10»); comparar en texto marcaría como cambiada una
     * tarifa idéntica. Se compara el valor numérico cuando ambos lo son.
     */
    private static function normalizeRate(mixed $rate): ?string
    {
        if ($rate === null || $rate === '') {
            return null;
        }

        $text = (string) $rate;

        if (! is_numeric($text)) {
            return $text;
        }

        return rtrim(rtrim(number_format((float) $text, 6, '.', ''), '0'), '.');
    }
}
