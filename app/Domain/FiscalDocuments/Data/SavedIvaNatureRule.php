<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Data;

use App\Domain\FiscalDocuments\Models\IvaNatureRule;

/**
 * Resultado de guardar una regla de naturaleza IVA.
 */
final readonly class SavedIvaNatureRule
{
    public function __construct(
        public IvaNatureRule $rule,
        public bool $created,
    ) {}
}
