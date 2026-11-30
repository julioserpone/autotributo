<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use Illuminate\Foundation\Http\FormRequest;

final class PersistForm102DeclarationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $company = $this->route('company');

        return $company instanceof Company
            && RolePermissions::sameTenant($company)
            && $this->user()?->can('create', TaxDeclaration::class) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'dependents' => ['nullable', 'integer', 'between:0,5'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
