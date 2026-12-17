<?php

declare(strict_types=1);

namespace App\Http\Requests\FiscalDocuments;

use App\Domain\FiscalDocuments\Enums\IvaNatureCatalog;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Captura masiva de naturaleza IVA por línea (F5-09c).
 */
final class BulkConfirmFiscalDocumentItemIvaNatureRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $document = $this->route('fiscal_document');

        return $user instanceof User
            && $document instanceof FiscalDocument
            && $user->can('update', $document);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $document = $this->route('fiscal_document');
        $direction = $document instanceof FiscalDocument
            ? $document->document_type->tradeDirection($document->direction)
            : 'purchases';

        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.line_number' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.iva_nature' => ['required', 'string', Rule::enum(IvaNatureCatalog::enumFor($direction))],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.max' => 'No se pueden confirmar más de 100 líneas a la vez.',
        ];
    }
}
