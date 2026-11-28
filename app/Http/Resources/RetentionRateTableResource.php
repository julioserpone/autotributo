<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateOption;
use App\Domain\Fiscal\Models\RetentionRateTable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read RetentionRateTable $resource
 */
final class RetentionRateTableResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'tax_type' => $this->resource->tax_type->value,
            'tax_type_label' => $this->resource->tax_type->label(),
            'name' => $this->resource->name,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_to' => $this->resource->effective_to?->toDateString(),
            'status' => $this->resource->status->value,
            'status_label' => $this->resource->status->label(),
            'revision' => $this->resource->revision,
            'published_at' => $this->resource->published_at?->toDateString(),
            'source_file_name' => $this->resource->source_file_name,
            'source_checksum' => $this->resource->source_checksum,
            'row_count' => $this->resource->row_count,
            'imported_by' => $this->resource->imported_by,
            'imported_at' => $this->resource->imported_at?->toIso8601String(),
            'activated_by' => $this->resource->activated_by,
            'activated_at' => $this->resource->activated_at?->toIso8601String(),
            'notes' => $this->resource->notes,
            'rates' => $this->resource->rates->map(
                static fn (RetentionRate $rate): array => [
                    'id' => $rate->id,
                    'code' => $rate->code,
                    'form_103_field' => $rate->form_103_field,
                    'rate' => $rate->rate === null ? null : (string) $rate->rate,
                    'rate_kind' => $rate->rate_kind->value,
                    'rate_kind_label' => $rate->rate_kind->label(),
                    'rate_expression' => $rate->rate_expression,
                    'changed_in_publication' => (bool) $rate->changed_in_publication,
                    'label' => $rate->label,
                    'legal_basis' => $rate->legal_basis,
                    'valid_from' => $rate->valid_from->toDateString(),
                    'valid_to' => $rate->valid_to?->toDateString(),
                    'options' => $rate->options->map(
                        static fn (RetentionRateOption $option): array => [
                            'id' => $option->id,
                            'rate' => $option->rate === null ? null : (string) $option->rate,
                            'condition_key' => $option->condition_key,
                            'condition_label' => $option->condition_label,
                            'legal_basis' => $option->legal_basis,
                            'display_order' => $option->display_order,
                        ],
                    )->values()->all(),
                ],
            )->values()->all(),
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
        ];
    }
}
