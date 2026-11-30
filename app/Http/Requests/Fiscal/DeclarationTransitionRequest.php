<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Transición del ciclo de vida de una declaración (F5-05).
 *
 * El motivo solo es obligatorio al pedir cambios y la referencia al
 * presentar; esa regla vive en la Action para que el mismo error aplique a
 * cualquier cliente. Una declaración de otro tenant responde 404.
 */
final class DeclarationTransitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $company = $this->route('company');
        $declaration = $this->route('declaration');

        if (! $company instanceof Company || ! $declaration instanceof TaxDeclaration) {
            abort(404);
        }

        if (! RolePermissions::sameTenant($company) || (int) $declaration->company_id !== (int) $company->id) {
            abort(404);
        }

        return $this->user()?->can('transition', $declaration) === true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
            'filed_reference' => ['nullable', 'string', 'max:120'],
        ];
    }
}
