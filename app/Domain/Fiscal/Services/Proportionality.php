<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Services;

use App\Domain\Shared\Values\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Factor de proporcionalidad del Formulario 104 (casillero 563).
 *
 * Mide la proporción de ventas **con derecho a crédito tributario** sobre el
 * total de ventas del período:
 *
 *     563 = (411 + 412 + 415 + 416 + 417 + 418 + 420) / 419
 *
 * El campo 420 (ventas netas con tarifa variable o reducida por decreto que
 * dan derecho a crédito) integra el numerador pero no el 419, que es el total
 * neto de operaciones. Cuando no hay ventas con tarifa variable el 420 es 0
 * y la fórmula equivale a la del formulario previo.
 *
 * Confirmado contra el formulario oficial (fila 49) y por la contadora el
 * 2026-11-28. El casillero 564 aplica este factor al IVA de compras comunes:
 *
 *     564 = (520 + 521 + 523 + 524 + 525 + 526 + 560) × 563
 *
 * con derecho pleno del 560 cuando `563 = 1` o el contador firma
 * `full_credit_560` (contabilidad separada por centro de costo).
 *
 * El factor se expresa con **6 decimales** y se redondea **HALF_UP**
 * (ADR-0002). Los importes son centavos enteros: no hay `float` en ningún
 * punto del cálculo.
 *
 * Si el total de ventas es cero, el factor es `null` (el casillero queda
 * vacío, no en cero): no hay actividad que prorratear.
 */
final class Proportionality
{
    /** Escala del factor, fijada por la arquitectura. */
    public const SCALE = 6;

    private function __construct() {}

    /**
     * Porción de ventas con derecho a crédito sobre el total de ventas.
     *
     * @return BigDecimal|null `null` si no hubo ventas en el período.
     */
    public static function creditRatio(Money $salesWithCredit, Money $totalSales): ?BigDecimal
    {
        self::assertNotNegative($salesWithCredit, 'ventas con derecho a crédito');
        self::assertNotNegative($totalSales, 'ventas totales');

        $withCredit = $salesWithCredit->toCents();
        $total = $totalSales->toCents();

        if ($total === 0) {
            return null;
        }

        if ($withCredit > $total) {
            throw new InvalidArgumentException('Las ventas con derecho a crédito no pueden superar el total de ventas.');
        }

        return BigDecimal::of($withCredit)
            ->dividedBy(BigDecimal::of($total), self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Aplica el factor a un importe (por ejemplo, el IVA de compras comunes)
     * con redondeo HALF_UP a centavos.
     */
    public static function apply(Money $amount, BigDecimal $factor): Money
    {
        return $amount->multipliedBy($factor);
    }

    private static function assertNotNegative(Money $amount, string $label): void
    {
        if ($amount->isNegative()) {
            throw new InvalidArgumentException("Las {$label} no pueden ser negativas: {$amount}");
        }
    }
}
