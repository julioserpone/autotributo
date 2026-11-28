<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionRateKind;

/**
 * Valida las filas de una tabla de retenciones antes de persistirlas.
 *
 * Devuelve la lista de incidencias (vacía = válido). Se usa en preview y en
 * commit, así que la contadora ve los errores antes de guardar.
 *
 * @return list<string>
 */
final readonly class ValidateRetentionRows
{
    /**
     * @param  list<RetentionTableRow>  $rows
     * @return list<string>
     */
    public function handle(array $rows): array
    {
        $issues = [];

        if ($rows === []) {
            return ['La tabla no tiene filas.'];
        }

        $codes = [];

        foreach ($rows as $index => $row) {
            $line = $index + 1;

            if (! preg_match('/^\d{3,4}[A-Z]?\d?$/', $row->code)) {
                $issues[] = "Fila {$line}: código inválido «{$row->code}».";
            }

            if (trim($row->label) === '') {
                $issues[] = "Fila {$line}: falta el concepto.";
            }

            if (isset($codes[$row->code])) {
                $issues[] = "Fila {$line}: código «{$row->code}» duplicado.";
            }

            $codes[$row->code] = true;

            match ($row->kind) {
                RetentionRateKind::Fixed => $this->validateFixed($row, $line, $issues),
                RetentionRateKind::Conditional => $this->validateConditional($row, $line, $issues),
                RetentionRateKind::None => null,
            };
        }

        return $issues;
    }

    /**
     * @param  list<string>  $issues
     */
    private function validateFixed(RetentionTableRow $row, int $line, array &$issues): void
    {
        if ($row->rate === null || ! is_numeric($row->rate)) {
            $issues[] = "Fila {$line}: tarifa única sin valor numérico.";

            return;
        }

        $value = (float) $row->rate;

        if ($value < 0 || $value > 100) {
            $issues[] = "Fila {$line}: tarifa fuera de rango ({$value}).";
        }
    }

    /**
     * @param  list<string>  $issues
     */
    private function validateConditional(RetentionTableRow $row, int $line, array &$issues): void
    {
        if ($row->rateExpression === null || trim($row->rateExpression) === '') {
            $issues[] = "Fila {$line}: tarifa condicional sin expresión.";
        }

        foreach ($row->options as $option) {
            $rate = $option['rate'] ?? null;

            if ($rate !== null && (! is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100)) {
                $issues[] = "Fila {$line}: opción de tarifa inválida «{$rate}».";
            }
        }
    }
}
