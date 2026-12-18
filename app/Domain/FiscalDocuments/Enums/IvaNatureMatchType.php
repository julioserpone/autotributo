<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Enums;

/**
 * Forma en que una regla de naturaleza IVA identifica una línea.
 *
 * `main_code` compara el código principal del ítem sin distinguir espacios ni
 * mayúsculas; `description` exige la descripción normalizada exacta (sin
 * acentos, mayúsculas y espacios colapsados). Las coincidencias por código
 * tienen precedencia sobre las de descripción.
 */
enum IvaNatureMatchType: string
{
    case MainCode = 'main_code';
    case Description = 'description';

    public function label(): string
    {
        return match ($this) {
            self::MainCode => 'Código principal del ítem',
            self::Description => 'Descripción exacta normalizada',
        };
    }
}
