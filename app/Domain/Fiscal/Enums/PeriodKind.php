<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

use InvalidArgumentException;

/**
 * Periodicidad de un período fiscal y de la declaración del IVA.
 *
 * El SRI declara el IVA con dos obligaciones distintas ("2011 Declaración de
 * IVA" mensual y "2021 Declaración Semestral de IVA") y, para ciertos
 * contribuyentes, con periodicidad anual. La periodicidad no es un detalle de
 * presentación: define el rango de fechas que se agrega, la clave del período
 * y el arrastre de crédito tributario.
 *
 * `month` en `fiscal_periods` sigue siendo el **mes de inicio** del período:
 * enero para el primer semestre y julio para el segundo. Así una sola columna
 * identifica el período dentro del año y la clave única incorpora el tipo.
 *
 * @see docs/01-architecture.md
 * @see docs/fiscal/form-104/especificacion-tecnica-104-v4.md §1.1
 */
enum PeriodKind: string
{
    case Monthly = 'monthly';

    case Semestral = 'semestral';

    case Annual = 'annual';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Mensual',
            self::Semestral => 'Semestral',
            self::Annual => 'Anual',
        };
    }

    /** Meses que cubre el período. */
    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Semestral => 6,
            self::Annual => 12,
        };
    }

    /**
     * Normaliza el mes recibido al **primer mes** del período.
     *
     * Un período semestral solo puede empezar en enero o julio; uno anual
     * siempre en enero. Normalizar aquí evita que dos combinaciones distintas
     * creen dos períodos para el mismo rango de fechas.
     */
    public function startMonth(int $month): int
    {
        $month = min(max($month, 1), 12);

        return match ($this) {
            self::Monthly => $month,
            self::Semestral => $month >= 7 ? 7 : 1,
            self::Annual => 1,
        };
    }

    /** Último mes del período, a partir de cualquier mes de su rango. */
    public function endMonth(int $month): int
    {
        return $this->startMonth($month) + $this->months() - 1;
    }

    /**
     * Número del período dentro del año: mes (1-12), semestre (1-2) o 1.
     */
    public function periodNumber(int $month): int
    {
        return match ($this) {
            self::Monthly => $this->startMonth($month),
            self::Semestral => $this->startMonth($month) === 1 ? 1 : 2,
            self::Annual => 1,
        };
    }

    /** Etiqueta legible en español, sin depender del locale de Carbon. */
    public function labelFor(int $year, int $month): string
    {
        return match ($this) {
            self::Monthly => sprintf('%s %d', self::monthName($this->startMonth($month)), $year),
            self::Semestral => sprintf(
                '%s semestre %d',
                $this->startMonth($month) === 1 ? 'Primer' : 'Segundo',
                $year,
            ),
            self::Annual => sprintf('Año %d', $year),
        };
    }

    /**
     * Opciones de período para la UI: valor de `month` y etiqueta.
     *
     * @return list<array{month: int, label: string}>
     */
    public function monthOptions(int $year): array
    {
        $months = match ($this) {
            self::Monthly => range(1, 12),
            self::Semestral => [1, 7],
            self::Annual => [1],
        };

        return array_map(
            fn (int $month): array => [
                'month' => $month,
                'label' => $this->labelFor($year, $month),
            ],
            $months,
        );
    }

    public static function fromValue(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::Monthly;
        }

        $kind = self::tryFrom($value);

        if (! $kind instanceof self) {
            throw new InvalidArgumentException(sprintf('Periodicidad desconocida: %s', $value));
        }

        return $kind;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $kind): string => $kind->value, self::cases());
    }

    private static function monthName(int $month): string
    {
        return [
            1 => 'Enero',
            2 => 'Febrero',
            3 => 'Marzo',
            4 => 'Abril',
            5 => 'Mayo',
            6 => 'Junio',
            7 => 'Julio',
            8 => 'Agosto',
            9 => 'Septiembre',
            10 => 'Octubre',
            11 => 'Noviembre',
            12 => 'Diciembre',
        ][$month] ?? '';
    }
}
