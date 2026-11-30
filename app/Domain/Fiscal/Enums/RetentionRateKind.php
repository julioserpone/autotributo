<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * Forma de la tarifa de un concepto de retención.
 *
 * - `Fixed`: una sola tarifa numérica (79 de los 127 conceptos de marzo 2026).
 * - `Conditional`: varias tarifas que dependen del caso — convenio de doble
 *   tributación, tipo de pago o tipo de beneficiario (48 conceptos).
 * - `None`: el concepto no aplica retención.
 */
enum RetentionRateKind: string
{
    case Fixed = 'fixed';
    case Conditional = 'conditional';
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Tarifa única',
            self::Conditional => 'Según el caso',
            self::None => 'No aplica',
        };
    }
}
