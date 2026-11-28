<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * Estado de una tabla de porcentajes de retención (ADR-0010).
 *
 * Solo `Active` se usa para resolver la tarifa de un documento. Una tabla
 * futura (por ejemplo, agosto 2026 antes de que el SRI publique el archivo) se
 * carga en `Draft` y la contadora la activa manualmente.
 */
enum RetentionTableStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Borrador',
            self::Active => 'Activa',
            self::Superseded => 'Reemplazada',
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }
}
