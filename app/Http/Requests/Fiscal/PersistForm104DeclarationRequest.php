<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Generación del borrador persistido del Formulario 104 (F5-02).
 *
 * Solo `owner` y `accountant` pueden generar la declaración; el asistente
 * mantiene acceso de lectura. Una empresa de otro tenant responde 404.
 */
final class PersistForm104DeclarationRequest extends FormRequest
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
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
