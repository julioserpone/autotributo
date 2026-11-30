<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Policies;

use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Enums\Ability;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Models\User;

/**
 * Acceso a las declaraciones tributarias (F5-02).
 *
 * Ver es de solo lectura para todos los roles con acceso a declaraciones;
 * generar o actualizar el borrador exige la habilidad de aprobación
 * (`owner` y `accountant`). El asistente no altera cifras fiscales.
 */
final class TaxDeclarationPolicy
{
    public function viewAny(User $user): bool
    {
        return RolePermissions::allows($user, Ability::DeclarationsView);
    }

    public function view(User $user, TaxDeclaration $declaration): bool
    {
        return $this->viewAny($user) && RolePermissions::sameTenant($declaration);
    }

    public function create(User $user): bool
    {
        return RolePermissions::allows($user, Ability::DeclarationsApprove);
    }

    public function update(User $user, TaxDeclaration $declaration): bool
    {
        return $this->create($user) && RolePermissions::sameTenant($declaration);
    }
}
