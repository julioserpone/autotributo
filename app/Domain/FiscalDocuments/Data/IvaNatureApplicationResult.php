<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Data;

/**
 * Resultado de aplicar una regla de naturaleza IVA a líneas pendientes.
 */
final readonly class IvaNatureApplicationResult
{
    public function __construct(
        public int $applied = 0,
        public int $documents = 0,
        public int $skippedLocked = 0,
    ) {}

    /**
     * @return array{applied: int, documents: int, skipped_locked: int}
     */
    public function toArray(): array
    {
        return [
            'applied' => $this->applied,
            'documents' => $this->documents,
            'skipped_locked' => $this->skippedLocked,
        ];
    }
}
