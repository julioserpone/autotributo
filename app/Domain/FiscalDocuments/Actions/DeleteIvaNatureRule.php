<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Models\User;

/**
 * Elimina una regla de naturaleza IVA sin revertir líneas ya clasificadas.
 *
 * Las líneas confirmadas por la regla conservan su naturaleza y su origen;
 * la FK `iva_nature_rule_id` queda nula al borrar la regla. La eliminación
 * deja auditoría para explicar por qué futuras líneas dejan de coincidir.
 */
final readonly class DeleteIvaNatureRule
{
    public function __construct(private RecordAudit $audit) {}

    public function handle(IvaNatureRule $rule, User $actor): void
    {
        $snapshot = [
            'direction' => $rule->direction,
            'match_type' => $rule->match_type->value,
            'pattern' => $rule->pattern,
            'iva_nature' => $rule->iva_nature,
        ];

        $this->audit->handle('iva_nature_rule.deleted', $rule, $snapshot, [], $actor->getKey());

        $rule->delete();
    }
}
