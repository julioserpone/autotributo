<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\FiscalDocuments\Data\SavedIvaNatureRule;
use App\Domain\FiscalDocuments\Enums\IvaNatureCatalog;
use App\Domain\FiscalDocuments\Enums\IvaNatureMatchType;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Domain\FiscalDocuments\Services\IvaNatureRuleMatcher;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use InvalidArgumentException;

/**
 * Crea o actualiza una regla de naturaleza IVA del tenant activo.
 *
 * La identidad lógica es `(tenant, dirección, tipo de coincidencia, patrón
 * normalizado)`. Si ya existe una regla para esa identidad se actualiza su
 * naturaleza en lugar de duplicarla; ambos casos dejan auditoría.
 */
final readonly class SaveIvaNatureRule
{
    public function __construct(
        private IvaNatureRuleMatcher $matcher,
        private RecordAudit $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, User $actor): SavedIvaNatureRule
    {
        $direction = (string) ($data['direction'] ?? '');
        $matchTypeInput = $data['match_type'] ?? '';
        $matchType = $matchTypeInput instanceof IvaNatureMatchType
            ? $matchTypeInput
            : IvaNatureMatchType::tryFrom((string) $matchTypeInput);

        if (! in_array($direction, ['sales', 'purchases'], true)) {
            throw new InvalidArgumentException('La dirección comercial de la regla no es válida.');
        }

        if ($matchType === null) {
            throw new InvalidArgumentException('El tipo de coincidencia de la regla no es válido.');
        }

        $nature = (string) ($data['iva_nature'] ?? '');

        if (! IvaNatureCatalog::isValidFor($direction, $nature)) {
            throw new InvalidArgumentException('La naturaleza IVA no corresponde a la dirección de la regla.');
        }

        $pattern = $this->matcher->normalizePattern($matchType, (string) ($data['pattern'] ?? ''));

        if ($pattern === '') {
            throw new InvalidArgumentException('El patrón de la regla no puede estar vacío.');
        }

        $tenantId = app(TenantContext::class)->id();

        $rule = IvaNatureRule::query()
            ->where('direction', $direction)
            ->where('match_type', $matchType->value)
            ->where('pattern', $pattern)
            ->first();

        $created = $rule === null;

        if ($rule === null) {
            $rule = IvaNatureRule::query()->create([
                'tenant_id' => $tenantId,
                'direction' => $direction,
                'match_type' => $matchType,
                'pattern' => $pattern,
                'iva_nature' => $nature,
                'is_active' => true,
                'created_by' => $actor->getKey(),
            ]);

            $this->audit->handle('iva_nature_rule.created', $rule, [], [
                'direction' => $rule->direction,
                'match_type' => $rule->match_type->value,
                'pattern' => $rule->pattern,
                'iva_nature' => $rule->iva_nature,
            ], $actor->getKey());

            return new SavedIvaNatureRule($rule->refresh(), true);
        }

        if ($rule->iva_nature !== $nature) {
            $previous = $rule->iva_nature;
            $rule->forceFill([
                'iva_nature' => $nature,
                'is_active' => true,
            ])->save();

            $this->audit->handle('iva_nature_rule.updated', $rule, [
                'iva_nature' => $previous,
            ], [
                'iva_nature' => $nature,
                'is_active' => true,
            ], $actor->getKey());

            $rule->refresh();
        }

        return new SavedIvaNatureRule($rule, false);
    }
}
