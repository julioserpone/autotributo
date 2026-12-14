<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Confirmación manual de un casillero del 104.
 *
 * Solo `owner` y `accountant` pueden confirmar cifras fiscales; el asistente
 * mantiene acceso de lectura. El motivo es obligatorio: sin él, el override no
 * se puede auditar ni explicar en la declaración.
 */
final class SaveForm104LineOverrideRequest extends FormRequest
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
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'period_kind' => ['nullable', 'string', Rule::in(PeriodKind::values())],
            'value_cents' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Indica el motivo del cambio: una cifra fiscal confirmada debe poder auditarse.',
        ];
    }
}
