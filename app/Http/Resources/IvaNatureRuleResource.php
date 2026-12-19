<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\FiscalDocuments\Enums\IvaNatureCatalog;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Regla de naturaleza IVA del tenant expuesta a la UI de revisión.
 *
 * @property-read IvaNatureRule $resource
 */
final class IvaNatureRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rule = $this->resource;
        $creator = $rule->relationLoaded('creator') ? $rule->getRelation('creator') : null;

        return [
            'id' => $rule->id,
            'direction' => $rule->direction,
            'match_type' => $rule->match_type->value,
            'match_type_label' => $rule->match_type->label(),
            'pattern' => $rule->pattern,
            'iva_nature' => $rule->iva_nature,
            'iva_nature_label' => IvaNatureCatalog::labelFor($rule->direction, $rule->iva_nature),
            'is_active' => $rule->is_active,
            'created_by' => $creator === null ? null : [
                'id' => (int) $creator->getKey(),
                'name' => (string) $creator->name,
            ],
            'created_at' => $rule->created_at?->toIso8601String(),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }
}
