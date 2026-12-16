<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\IvaQuestion;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Confirmación del cuestionario del paso 2 del 104 (F5-09b).
 *
 * Todas las preguntas viajan como booleanos. La pregunta de materiales de
 * construcción es obligatoria (el SRI no deja avanzar sin responderla); las
 * derivadas se recalculan en el servidor aunque el cliente las envíe.
 */
final class SaveIvaDeclarationProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $company = $this->route('company');

        if (! $company instanceof Company || ! RolePermissions::sameTenant($company)) {
            abort(404);
        }

        return $this->user()?->can('create', TaxDeclaration::class) === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'period_kind' => ['nullable', 'string', Rule::in(PeriodKind::values())],
            'answers' => ['required', 'array'],
        ];

        foreach (IvaQuestion::ordered() as $question) {
            $rules['answers.'.$question->value] = $question->isMandatory()
                ? ['required', 'boolean']
                : ['nullable', 'boolean'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'answers.construction_materials.required' => 'Responde si realiza operaciones con materiales de construcción: el SRI exige esa respuesta antes de generar el formulario.',
        ];
    }
}
