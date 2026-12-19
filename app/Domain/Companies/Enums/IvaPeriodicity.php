<?php

declare(strict_types=1);

namespace App\Domain\Companies\Enums;

/**
 * Periodicidad con la que el contribuyente declara el IVA (Formulario 104).
 *
 * El SRI asigna mensual o semestral según las obligaciones del contribuyente.
 * El dato lo conoce el contador y se configura en el perfil tributario; no se
 * deduce de los comprobantes.
 */
enum IvaPeriodicity: string
{
    case Monthly = 'monthly';

    case Semestral = 'semestral';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Mensual',
            self::Semestral => 'Semestral',
        };
    }
}
