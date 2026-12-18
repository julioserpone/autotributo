<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Línea de detalle de un comprobante con su clasificación (F3-05).
 *
 * La bandeja necesita ver por qué un ítem quedó en revisión, así que además del
 * estado se expone la categoría asignada, el método, la confianza y el motivo
 * de la sugerencia cuando existe.
 *
 * @property-read FiscalDocumentItem $resource
 */
final class FiscalDocumentItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $item = $this->resource;
        $classification = $item->relationLoaded('classification') ? $item->getRelation('classification') : null;

        $reviewer = $item->relationLoaded('ivaNatureReviewer') ? $item->getRelation('ivaNatureReviewer') : null;

        return [
            'id' => $item->id,
            'line_number' => $item->line_number,
            'description' => $item->description,
            'main_code' => $item->main_code,
            'auxiliary_code' => $item->auxiliary_code,
            'quantity' => (string) $item->quantity,
            'unit_price' => (string) $item->unit_price,
            'discount' => (string) $item->discount,
            'subtotal_cents' => (int) $item->subtotal_cents,
            'total_cents' => (int) $item->total_cents,
            'taxes' => $item->relationLoaded('taxes')
                ? $item->taxes->map(static fn ($tax): array => [
                    'tax_code' => (string) $tax->tax_code,
                    'sri_percentage_code' => (string) $tax->sri_percentage_code,
                    'rate' => (string) $tax->rate,
                    'base_cents' => (int) $tax->base_cents,
                    'amount_cents' => (int) $tax->amount_cents,
                ])->values()->all()
                : [],
            'iva_nature' => [
                'value' => $item->iva_nature,
                'status' => $item->iva_nature_status ?? FiscalDocumentItem::IVA_NATURE_PENDING,
                'source' => $item->iva_nature_source ?? ($item->hasConfirmedIvaNature() ? FiscalDocumentItem::SOURCE_MANUAL : null),
                'note' => $item->iva_nature_note,
                'rule' => $this->rule($item),
                'reviewed_by' => $reviewer === null ? null : [
                    'id' => (int) $reviewer->getKey(),
                    'name' => (string) $reviewer->name,
                ],
                'reviewed_at' => $item->iva_nature_reviewed_at?->toIso8601String(),
            ],
            'classification' => [
                'status' => $item->classification_status,
                'expense_category_id' => $item->expense_category_id === null ? null : (int) $item->expense_category_id,
                'expense_category' => $this->category($item),
                'method' => $classification?->method?->value,
                'confidence' => $classification === null ? null : (float) $classification->confidence,
                'prompt_version' => $classification?->prompt_version,
            ],
        ];
    }

    /**
     * @return array{id: int, match_type: string, pattern: string}|null
     */
    private function rule(FiscalDocumentItem $item): ?array
    {
        if (! $item->relationLoaded('ivaNatureRule')) {
            return null;
        }

        $rule = $item->getRelation('ivaNatureRule');

        if (! $rule instanceof IvaNatureRule) {
            return null;
        }

        return [
            'id' => (int) $rule->getKey(),
            'match_type' => (string) $rule->match_type->value,
            'pattern' => (string) $rule->pattern,
        ];
    }

    /**
     * @return array{id: int, code: string, name: string}|null
     */
    private function category(FiscalDocumentItem $item): ?array
    {
        $category = $item->relationLoaded('expenseCategory') ? $item->getRelation('expenseCategory') : null;

        if ($category === null) {
            return null;
        }

        return [
            'id' => (int) $category->getKey(),
            'code' => (string) $category->code,
            'name' => (string) $category->name,
        ];
    }
}
