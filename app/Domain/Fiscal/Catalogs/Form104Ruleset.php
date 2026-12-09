<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Catalogs;

use Illuminate\Support\Carbon;

/**
 * Ruleset del Formulario 104 vigente para un período fiscal.
 *
 * El formulario no tiene una sola estructura de casilleros: el bloque del 5 %
 * de materiales de construcción nació en abril-2024 para ventas y en
 * febrero-2025 para compras. La versión se resuelve por la **fecha del período
 * declarado**, no por la fecha de presentación ni por la de importación del
 * XML.
 *
 * @see docs/fiscal/form-104/especificacion-tecnica-104-v4.md §5.4
 */
enum Form104Ruleset: string
{
    case V2025_02_CURRENT = 'FORM_104_V2025_02_CURRENT';

    case V2024_04_TO_2025_01 = 'FORM_104_V2024_04_TO_2025_01';

    case V2016_NAC_0210_PRE_5PCT = 'FORM_104_V2016_NAC_0210_PRE_5PCT';

    case LEGACY_PRE_2016 = 'LEGACY_PRE_2016';

    /**
     * Ruleset aplicable a un período fiscal (año y mes).
     *
     * Los cortes son inclusivos: el período 2024-04 ya usa el formulario con
     * ventas al 5 %, y 2025-02 incorpora además las compras al 5 %.
     */
    public static function forPeriod(int $year, int $month): self
    {
        $period = $year * 100 + $month;

        return match (true) {
            $period >= 2025_02 => self::V2025_02_CURRENT,
            $period >= 2024_04 => self::V2024_04_TO_2025_01,
            $period >= 2016_06 => self::V2016_NAC_0210_PRE_5PCT,
            default => self::LEGACY_PRE_2016,
        };
    }

    public static function forDate(Carbon $date): self
    {
        return self::forPeriod((int) $date->year, (int) $date->month);
    }

    /**
     * ¿El ruleset tiene casilleros propios (425/435/445) para ventas al 5 %?
     */
    public function hasFivePercentSales(): bool
    {
        return match ($this) {
            self::V2025_02_CURRENT, self::V2024_04_TO_2025_01 => true,
            self::V2016_NAC_0210_PRE_5PCT, self::LEGACY_PRE_2016 => false,
        };
    }

    /**
     * ¿El ruleset tiene casilleros propios (540/550/560) para compras al 5 %?
     */
    public function hasFivePercentPurchases(): bool
    {
        return $this === self::V2025_02_CURRENT;
    }

    /**
     * ¿El ruleset tiene mapa de casilleros implementado?
     */
    public function isMapped(): bool
    {
        return $this !== self::LEGACY_PRE_2016;
    }

    public function label(): string
    {
        return match ($this) {
            self::V2025_02_CURRENT => 'Vigente desde 2025-02 (5 % en ventas y compras)',
            self::V2024_04_TO_2025_01 => '2024-04 a 2025-01 (5 % solo en ventas)',
            self::V2016_NAC_0210_PRE_5PCT => '2016-06 a 2024-03 (sin bloque 5 %)',
            self::LEGACY_PRE_2016 => 'Anterior a 2016-06 (sin mapa de casilleros)',
        };
    }
}
