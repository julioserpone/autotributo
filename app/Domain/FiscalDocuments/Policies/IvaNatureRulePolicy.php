<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Policies;

use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Domain\Tenancy\Enums\Ability;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Models\User;

/**
 * Reglas de naturaleza IVA definidas por el contador.
 *
 * Consultar requiere `fiscal_documents.view`; crear, redefinir o eliminar
 * exige `rules.manage` (Owner y Accountant en la matriz de roles) y que la
 * regla pertenezca al tenant activo.
 */
final class IvaNatureRulePolicy
{
    public function viewAny(User $user): bool
    {
        return RolePermissions::allows($user, Ability::FiscalDocumentsView);
    }

    public function view(User $user, IvaNatureRule $rule): bool
    {
        return $this->viewAny($user) && RolePermissions::sameTenant($rule);
    }

    public function create(User $user): bool
    {
        return RolePermissions::allows($user, Ability::RulesManage);
    }

    public function update(User $user, IvaNatureRule $rule): bool
    {
        return $this->create($user) && RolePermissions::sameTenant($rule);
    }

    public function delete(User $user, IvaNatureRule $rule): bool
    {
        return $this->update($user, $rule);
    }
}
