<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Exceptions;

use App\Domain\Fiscal\Enums\DeclarationStatus;
use RuntimeException;

/**
 * Violación del ciclo de vida de una declaración (F5-05).
 *
 * Cubre transiciones no permitidas, versiones nuevas sin motivo y cambios de
 * contenido sobre una declaración bloqueada. `statusCode()` distingue el
 * conflicto de estado (409) del dato faltante (422) para la API.
 */
final class DeclarationLifecycleViolation extends RuntimeException
{
    private function __construct(string $message, private readonly int $statusCode)
    {
        parent::__construct($message);
    }

    public static function invalidTransition(DeclarationStatus $from, DeclarationStatus $to): self
    {
        return new self(sprintf(
            'No se puede pasar de «%s» a «%s».',
            $from->label(),
            $to->label(),
        ), 409);
    }

    public static function reasonRequired(): self
    {
        return new self(
            'Indica el motivo del cambio: una declaración aprobada o presentada no se modifica sin dejar rastro.',
            422,
        );
    }

    public static function referenceRequired(): self
    {
        return new self(
            'Registra la referencia de la presentación (número de declaración o comprobante del SRI).',
            422,
        );
    }

    public static function unjustifiedDifferences(int $count): self
    {
        return new self(sprintf(
            'La declaración tiene %d diferencia(s) con el cálculo actual. Justifícalas antes de aprobar o regenera la versión.',
            $count,
        ), 422);
    }

    public static function immutable(DeclarationStatus $status): self
    {
        return new self(sprintf(
            'La declaración está en estado «%s» y no admite cambios de contenido. Genera una versión nueva.',
            $status->label(),
        ), 409);
    }

    public static function periodLocked(): self
    {
        return new self(
            'El período está cerrado y no admite cambios manuales. Reábrelo o genera una versión nueva de la declaración.',
            409,
        );
    }

    /**
     * Validaciones del SRI que impiden aprobar o cerrar mientras existan.
     *
     * @param  list<string>  $messages
     */
    public static function validationFindings(array $messages): self
    {
        return new self(sprintf(
            'La declaración no cumple las validaciones del SRI: %s',
            implode(' ', $messages),
        ), 422);
    }

    public static function profileLocked(): self
    {
        return new self(
            'El cuestionario del período ya tiene una declaración aprobada o presentada. Genera una versión nueva antes de cambiar el perfil.',
            409,
        );
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
