<?php

declare(strict_types=1);

namespace App\Http\Requests\FiscalDocuments;

use App\Domain\FiscalDocuments\Enums\IvaNatureCatalog;
use App\Domain\FiscalDocuments\Enums\IvaNatureMatchType;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta o actualización explícita de una regla de naturaleza IVA.
 */
final class StoreIvaNatureRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can('create', IvaNatureRule::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $direction = (string) $this->input('direction', 'purchases');
        $direction = in_array($direction, ['sales', 'purchases'], true) ? $direction : 'purchases';

        return [
            'direction' => ['required', 'string', Rule::in(['sales', 'purchases'])],
            'match_type' => ['required', Rule::enum(IvaNatureMatchType::class)],
            'pattern' => ['required', 'string', 'max:255'],
            'iva_nature' => ['required', 'string', Rule::enum(IvaNatureCatalog::enumFor($direction))],
            'apply_pending' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('pattern')) {
                    return;
                }

                if (trim((string) $this->input('pattern', '')) === '') {
                    $validator->errors()->add('pattern', 'El patrón de la regla no puede estar vacío.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'iva_nature.enum' => 'La naturaleza IVA no corresponde a la dirección de la regla.',
            'match_type.enum' => 'El tipo de coincidencia no es válido.',
        ];
    }
}
