<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * Estados del ciclo de vida de una declaración tributaria (F5-05).
 *
 * Una declaración aprobada o presentada es inmutable: cualquier cambio de
 * cifras obliga a generar la versión siguiente, que deja la anterior en
 * `superseded`. El histórico de transiciones queda en
 * `declaration_status_events`.
 */
enum DeclarationStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Filed = 'filed';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Borrador',
            self::InReview => 'En revisión',
            self::Approved => 'Aprobada',
            self::Filed => 'Presentada',
            self::Superseded => 'Reemplazada',
        };
    }

    /** Un estado bloqueado no admite cambios de contenido. */
    public function isLocked(): bool
    {
        return in_array($this, [self::Approved, self::Filed, self::Superseded], true);
    }

    public function isFinal(): bool
    {
        return $this === self::Filed || $this === self::Superseded;
    }

    /**
     * Transiciones permitidas. Volver a borrador solo es válido cuando la
     * contadora solicita cambios sobre una declaración en revisión.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return false;
        }

        return match ($this) {
            self::Draft => in_array($next, [self::InReview, self::Superseded], true),
            self::InReview => in_array($next, [self::Approved, self::Draft, self::Superseded], true),
            self::Approved => in_array($next, [self::Filed, self::Superseded], true),
            self::Filed => $next === self::Superseded,
            self::Superseded => false,
        };
    }

    /**
     * Estados que ya no aceptan regeneración en el mismo registro.
     *
     * @return list<string>
     */
    public static function lockedValues(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->isLocked()),
        ));
    }
}
