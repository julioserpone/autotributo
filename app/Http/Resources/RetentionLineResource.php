<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\FiscalDocuments\Models\RetentionLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Línea de retención con estado de clasificación manual.
 *
 * @property-read RetentionLine $resource
 */
final class RetentionLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;
        $rate = $line->relationLoaded('retentionRate') ? $line->getRelation('retentionRate') : null;

        return [
            'id' => (int) $line->getKey(),
            'tax_type' => (string) $line->tax_type,
            'retention_code' => $line->retention_code,
            'retention_rate' => $rate === null ? null : [
                'code' => $rate->code,
                'label' => $rate->label,
            ],
            'base_cents' => (int) $line->base_cents,
            'rate' => (string) $line->rate,
            'amount_cents' => (int) $line->amount_cents,
            'support_document_type' => $line->support_document_type,
            'document_number' => $line->document_number,
            'support_document_date' => $line->support_document_date?->toDateString(),
            'requires_review' => $line->retention_code === null,
        ];
    }
}
