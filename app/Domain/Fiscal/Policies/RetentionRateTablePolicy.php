<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Policies;

use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Tenancy\Enums\Ability;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Models\User;

/**
 * Gestión de las tablas de porcentajes de retención (ADR-0010).
 *
 * La lectura sigue abierta a cualquier usuario con `FiscalDocumentsView`;
 * la escritura (carga, copia, activación, eliminación) requiere
 * `CatalogsManage`, que tienen `Owner` y `Accountant`.
 */
final class RetentionRateTablePolicy
{
    public function viewAny(User $user): bool
    {
        return RolePermissions::allows($user, Ability::FiscalDocumentsView);
    }

    public function view(User $user, RetentionRateTable $table): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user): bool
    {
        return RolePermissions::allows($user, Ability::CatalogsManage);
    }
}
