<?php

declare(strict_types=1);

use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Classification\Policies\ClassificationPolicy;
use App\Domain\Classification\Policies\ExpenseCategoryPolicy;
use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Models\FiscalFinding;
use App\Domain\Fiscal\Models\FiscalSignoffReview;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Policies\FiscalCatalogPolicy;
use App\Domain\Fiscal\Policies\FiscalFindingPolicy;
use App\Domain\Fiscal\Policies\FiscalSignoffPolicy;
use App\Domain\Fiscal\Policies\TaxDeclarationPolicy;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Policies\FiscalDocumentPolicy;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'policy-tenant']);
    app(TenantContext::class)->initialize($this->tenant);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * Usuario con un rol real dentro del tenant activo.
 */
function policyUserWithRole(MembershipRole $role): User
{
    $user = User::factory()->create();

    $user->assignRole(Role::firstOrCreate([
        'name' => $role->value,
        'guard_name' => 'web',
        'tenant_id' => test()->tenant->id,
    ]));

    return $user;
}

it('una revisión se autoriza solo dentro del tenant activo', function (): void {
    $accountant = policyUserWithRole(MembershipRole::Accountant);
    $viewer = policyUserWithRole(MembershipRole::Viewer);

    $review = new FiscalSignoffReview(['tenant_id' => $this->tenant->id]);
    $foreign = new FiscalSignoffReview(['tenant_id' => $this->tenant->id + 999]);

    $policy = new FiscalSignoffPolicy;

    expect($policy->view($accountant, $review))->toBeTrue()
        ->and($policy->view($accountant, $foreign))->toBeFalse()
        ->and($policy->view($viewer, $review))->toBeTrue();
});

it('las políticas de catálogo respetan la matriz de roles', function (MembershipRole $role, bool $expected): void {
    $user = policyUserWithRole($role);

    $policy = new FiscalCatalogPolicy;

    expect($policy->viewAny($user))->toBe($expected);
})->with([
    [MembershipRole::Owner, true],
    [MembershipRole::Accountant, true],
    [MembershipRole::Assistant, true],
    [MembershipRole::Viewer, true],
]);

it('la política de categorías deniega a usuarios sin rol', function (): void {
    $user = User::factory()->create();
    $policy = new ExpenseCategoryPolicy;

    expect($policy->viewAny($user))->toBeFalse()
        ->and($policy->view($user, new ExpenseCategory))->toBeFalse();
});

it('una fila de retención compara sus campos frente a otra', function (): void {
    $base = new RetentionTableRow(code: '303', label: 'Servicios', rate: '10');

    expect($base->differsFrom(new RetentionTableRow(code: '303', label: 'Servicios', rate: '10')))->toBeFalse()
        ->and($base->differsFrom(new RetentionTableRow(code: '303', label: 'Otro', rate: '10')))->toBeTrue()
        ->and($base->differsFrom(new RetentionTableRow(code: '303', label: 'Servicios', rate: '2')))->toBeTrue();
});
it('la política de clasificaciones exige revisión para decidir y tenant para ver', function (): void {
    $accountant = policyUserWithRole(MembershipRole::Accountant);
    $viewer = policyUserWithRole(MembershipRole::Viewer);

    $own = new Classification(['tenant_id' => $this->tenant->id]);
    $foreign = new Classification(['tenant_id' => $this->tenant->id + 999]);

    $policy = new ClassificationPolicy;

    expect($policy->viewAny($viewer))->toBeTrue()
        ->and($policy->view($viewer, $own))->toBeTrue()
        ->and($policy->view($viewer, $foreign))->toBeFalse()
        ->and($policy->reviewAny($viewer))->toBeFalse()
        ->and($policy->review($viewer, $own))->toBeFalse()
        ->and($policy->reviewAny($accountant))->toBeTrue()
        ->and($policy->review($accountant, $own))->toBeTrue()
        ->and($policy->review($accountant, $foreign))->toBeFalse();
});

it('la política de hallazgos separa lectura de detección', function (): void {
    $accountant = policyUserWithRole(MembershipRole::Accountant);
    $viewer = policyUserWithRole(MembershipRole::Viewer);

    $own = new FiscalFinding(['tenant_id' => $this->tenant->id]);
    $foreign = new FiscalFinding(['tenant_id' => $this->tenant->id + 999]);

    $policy = new FiscalFindingPolicy;

    expect($policy->viewAny($viewer))->toBeTrue()
        ->and($policy->view($viewer, $own))->toBeTrue()
        ->and($policy->view($viewer, $foreign))->toBeFalse()
        ->and($policy->update($viewer, $own))->toBeFalse()
        ->and($policy->detect($viewer))->toBeFalse()
        ->and($policy->update($accountant, $own))->toBeTrue()
        ->and($policy->update($accountant, $foreign))->toBeFalse()
        ->and($policy->detect($accountant))->toBeTrue();
});

it('la política de declaraciones reserva la creación a quien aprueba', function (): void {
    $accountant = policyUserWithRole(MembershipRole::Accountant);
    $assistant = policyUserWithRole(MembershipRole::Assistant);

    $own = new TaxDeclaration(['tenant_id' => $this->tenant->id]);
    $foreign = new TaxDeclaration(['tenant_id' => $this->tenant->id + 999]);

    $policy = new TaxDeclarationPolicy;

    expect($policy->viewAny($assistant))->toBeTrue()
        ->and($policy->view($assistant, $own))->toBeTrue()
        ->and($policy->create($assistant))->toBeFalse()
        ->and($policy->create($accountant))->toBeTrue()
        ->and($policy->update($accountant, $own))->toBeTrue()
        ->and($policy->update($accountant, $foreign))->toBeFalse()
        ->and($policy->transition($accountant, $own))->toBeTrue();
});

it('la política de comprobantes niega la eliminación y permite exportar', function (): void {
    $assistant = policyUserWithRole(MembershipRole::Assistant);
    $viewer = policyUserWithRole(MembershipRole::Viewer);

    $own = new FiscalDocument(['tenant_id' => $this->tenant->id]);
    $foreign = new FiscalDocument(['tenant_id' => $this->tenant->id + 999]);

    $policy = new FiscalDocumentPolicy;

    expect($policy->viewAny($viewer))->toBeTrue()
        ->and($policy->view($viewer, $own))->toBeTrue()
        ->and($policy->view($viewer, $foreign))->toBeFalse()
        ->and($policy->update($viewer, $own))->toBeFalse()
        ->and($policy->update($assistant, $own))->toBeTrue()
        ->and($policy->export($viewer))->toBeFalse()
        ->and($policy->export($assistant))->toBeTrue()
        ->and($policy->delete($assistant, $own))->toBeFalse();
});
