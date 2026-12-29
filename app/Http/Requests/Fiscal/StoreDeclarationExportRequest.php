<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Solicitud de exportación de una declaración (F5-08).
 *
 * Solo `owner` y `accountant` pueden exportar (US-27); el visor y el asistente
 * no descargan datos sensibles. Una declaración o empresa de otro tenant
 * responde 404 antes de validar el formato.
 */
final class StoreDeclarationExportRequest extends FormRequest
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

        return $this->user()?->can('export', $declaration) === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'format' => ['required', 'string', Rule::in(['pdf', 'xlsx'])],
        ];
    }
}
