<?php

declare(strict_types=1);

namespace App\Http\Requests\FiscalDocuments;

use App\Domain\FiscalDocuments\Enums\IvaNatureCatalog;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Captura explícita de la naturaleza IVA de una línea (F5-09c).
 *
 * `create_rule` pide además crear (o actualizar) una regla del estudio a
 * partir del código principal o descripción de la línea; exige `rules.manage`
 * porque las reglas solo las define quien administra criterios fiscales.
 */
final class ConfirmFiscalDocumentItemIvaNatureRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $document = $this->route('fiscal_document');

        if (! $user instanceof User || ! $document instanceof FiscalDocument || ! $user->can('update', $document)) {
            return false;
        }

        if ($this->boolean('create_rule') && ! $user->can('create', IvaNatureRule::class)) {
            return false;
        }

        return true;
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
            'iva_nature' => ['required', 'string', Rule::enum(IvaNatureCatalog::enumFor($direction))],
            'note' => ['nullable', 'string', 'max:500'],
            'create_rule' => ['sometimes', 'boolean'],
        ];
    }
}
