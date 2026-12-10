<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Fiscal\Catalogs\FiscalSignoffStageCatalog;
use App\Domain\Fiscal\Models\FiscalSignoffReview;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StoreFiscalSignoffReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('reviewAny', FiscalSignoffReview::class) ?? false;
    }

    /**
     * Una etapa inexistente responde 404 antes de validar el cuerpo: el cliente
     * pide una etapa que no existe, no un formulario con errores de campos.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in(['approved', 'changes_requested'])],
            'stage_version' => ['required', 'integer', 'min:1'],
            'stage_fingerprint' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            // Toda decisión fiscal (aprobar o devolver) exige la evidencia
            // revisada: el acta no se sostiene con un clic sin observaciones.
            'comments' => ['required', 'string', 'max:5000'],
        ];
    }

    /**
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        $stage = $this->route('stage');

        if (is_string($stage) && FiscalSignoffStageCatalog::find($stage) === null) {
            abort(404);
        }

        parent::failedValidation($validator);
    }
}
