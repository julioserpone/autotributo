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
 * Guardado de la declaración definitiva del 104 (F5-09g).
 *
 * Solo `owner` y `accountant` pueden cerrar una declaración: el asistente
 * mantiene acceso de lectura. El motivo es opcional salvo que exista una
 * versión bloqueada, caso que valida la Action con el mensaje del ciclo de
 * vida.
 */
final class FinalizeForm104DeclarationRequest extends FormRequest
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
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
