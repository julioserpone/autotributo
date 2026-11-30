<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Exceptions;

use RuntimeException;

/**
 * El período no está listo para generar una declaración persistida (F5-02).
 *
 * Ocurre cuando no hay comprobantes procesados o cuando la última agregación
 * falló. Guardar una declaración sobre agregados incompletos produciría cifras
 * fiscales falsas.
 */
final class FiscalDeclarationNotReady extends RuntimeException
{
    public static function withoutPeriod(): self
    {
        return new self(
            'El período no tiene comprobantes procesados. Sincroniza con el SRI o recalcula los agregados antes de generar el borrador.',
        );
    }

    public static function aggregationFailed(?string $reason): self
    {
        $detail = $reason !== null && $reason !== ''
            ? $reason
            : 'La agregación del período no ha terminado.';

        return new self("No se puede generar el borrador: los agregados del período no están completos. {$detail}");
    }
}
