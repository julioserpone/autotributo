<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Data;

/**
 * Resultado parcial de una captura masiva de naturaleza IVA.
 *
 * Los ids/líneas inexistentes se informan sin abortar el lote; el motivo de
 * un fallo interno no se expone (queda en el log).
 */
final readonly class BulkIvaNatureResult
{
    /**
     * @param  list<array{id: int, reason: string}>  $failed
     */
    public function __construct(
        public int $updated,
        public array $failed,
    ) {}
}
