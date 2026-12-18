<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Services;

use App\Domain\FiscalDocuments\Enums\IvaNatureMatchType;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use Illuminate\Support\Str;

/**
 * Compara reglas de naturaleza IVA contra una línea del comprobante.
 *
 * La normalización coincide con la de `normalized_description` de los ítems
 * (sin acentos, mayúsculas y espacios colapsados). El orden de precedencia lo
 * fija este servicio: primero reglas por código principal y después reglas por
 * descripción exacta, de modo que la coincidencia más específica gana.
 */
final class IvaNatureRuleMatcher
{
    /**
     * @param  iterable<int, IvaNatureRule>  $rules
     */
    public function firstMatch(iterable $rules, FiscalDocumentItem $item): ?IvaNatureRule
    {
        $byCode = [];
        $byDescription = [];

        foreach ($rules as $rule) {
            if (! $rule instanceof IvaNatureRule) {
                continue;
            }

            if ($rule->match_type === IvaNatureMatchType::MainCode) {
                $byCode[] = $rule;
            } elseif ($rule->match_type === IvaNatureMatchType::Description) {
                $byDescription[] = $rule;
            }
        }

        foreach ([$byCode, $byDescription] as $group) {
            foreach ($group as $rule) {
                if ($this->matches($rule, $item)) {
                    return $rule;
                }
            }
        }

        return null;
    }

    public function matches(IvaNatureRule $rule, FiscalDocumentItem $item): bool
    {
        return match ($rule->match_type) {
            IvaNatureMatchType::MainCode => $this->normalizeCode((string) ($item->main_code ?? '')) === $rule->pattern,
            IvaNatureMatchType::Description => $this->normalizeDescription((string) ($item->normalized_description ?? '')) === $rule->pattern,
        };
    }

    public function normalizePattern(IvaNatureMatchType $matchType, string $pattern): string
    {
        return match ($matchType) {
            IvaNatureMatchType::MainCode => $this->normalizeCode($pattern),
            IvaNatureMatchType::Description => $this->normalizeDescription($pattern),
        };
    }

    public function normalizeCode(string $value): string
    {
        return Str::upper(trim($value));
    }

    public function normalizeDescription(string $value): string
    {
        $ascii = Str::ascii($value);
        $collapsed = preg_replace('/\s+/u', ' ', $ascii) ?? $ascii;

        return Str::upper(trim($collapsed));
    }
}
