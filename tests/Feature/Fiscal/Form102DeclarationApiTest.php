<?php

declare(strict_types=1);

use App\Domain\Classification\Enums\ClassificationMethod;
use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\BuildForm102Draft;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Models\PersonalExpenseCap;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-102']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = form102User($this->tenant, MembershipRole::Owner);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919001',
    ]);

    PersonalExpenseCap::query()->create([
        'fiscal_year' => 2026,
        'category_code' => 'global',
        'dependents' => 0,
        'cap_cents' => 8_000_000,
        'baskets' => 7,
        'basic_food_basket_cents' => 1_100_000,
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    PersonalExpenseCap::query()->create([
        'fiscal_year' => 2026,
        'category_code' => 'catastrophic_illness',
        'dependents' => 0,
        'cap_cents' => 30_000_000,
        'baskets' => 100,
        'basic_food_basket_cents' => 1_100_000,
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    $this->education = ExpenseCategory::query()->create([
        'code' => 'EDU',
        'name' => 'Educación',
        'is_personal_deductible' => true,
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    $this->health = ExpenseCategory::query()->create([
        'code' => 'HEALTH',
        'name' => 'Salud',
        'is_personal_deductible' => true,
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    $this->business = ExpenseCategory::query()->create([
        'code' => 'BUS',
        'name' => 'Operativo',
        'is_personal_deductible' => false,
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * Crea un comprobante con un ítem clasificado en la categoría indicada.
 */
function form102ClassifiedItem(ExpenseCategory $category, int $cents, string $issueDate = '2026-06-15'): FiscalDocumentItem
{
    $document = FiscalDocument::factory()->create([
        'tenant_id' => test()->tenant->id,
        'company_id' => test()->company->id,
        'access_key' => str_pad((string) random_int(1, 999_999_999), 49, '0', STR_PAD_LEFT),
        'issue_date' => $issueDate,
        'document_type' => '01',
        'direction' => 'received',
        'subtotal_cents' => $cents,
        'tax_cents' => 0,
        'total_cents' => $cents,
    ]);

    $item = FiscalDocumentItem::query()->create([
        'tenant_id' => test()->tenant->id,
        'fiscal_document_id' => $document->id,
        'line_number' => 1,
        'description' => 'Ítem de prueba',
        'normalized_description' => 'item de prueba',
        'subtotal_cents' => $cents,
        'total_cents' => $cents,
    ]);

    Classification::query()->create([
        'tenant_id' => test()->tenant->id,
        'fiscal_document_item_id' => $item->id,
        'expense_category_id' => $category->id,
        'method' => ClassificationMethod::Rule->value,
        'status' => 'suggested',
    ]);

    return $item;
}

it('genera el borrador del 102 consolidando gastos personales deducibles', function (): void {
    form102ClassifiedItem($this->education, 1_000_000);
    form102ClassifiedItem($this->education, 500_000, '2026-08-01');
    form102ClassifiedItem($this->health, 300_000);
    form102ClassifiedItem($this->business, 900_000);
    form102ClassifiedItem($this->education, 700_000, '2025-06-01');

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102?year=2026&dependents=0');

    $response->assertOk()
        ->assertJsonPath('data.period.form_code', '102')
        ->assertJsonPath('data.period.year', 2026)
        ->assertJsonCount(2, 'data.lines')
        ->assertJsonPath('data.lines.0.category_code', 'EDU')
        ->assertJsonPath('data.lines.0.total_cents', 1_500_000)
        ->assertJsonPath('data.lines.0.documents_count', 2)
        ->assertJsonPath('data.lines.1.category_code', 'HEALTH')
        ->assertJsonPath('data.caps.global_total_cents', 1_800_000)
        ->assertJsonPath('data.caps.global_cap_cents', 8_000_000)
        ->assertJsonPath('data.caps.excess_cents', 0)
        ->assertJsonPath('data.caps.catastrophic_cap_cents', 30_000_000)
        ->assertJsonPath('data.caps.baskets', 7)
        ->assertJsonPath('data.status.draft', true);
});

it('calcula el exceso cuando supera el tope global y limita las cargas a cinco', function (): void {
    PersonalExpenseCap::query()->create([
        'fiscal_year' => 2026,
        'category_code' => 'global',
        'dependents' => 5,
        'cap_cents' => 2_000_000,
        'baskets' => 20,
        'basic_food_basket_cents' => 1_100_000,
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    form102ClassifiedItem($this->education, 3_000_000);

    // El contrato HTTP rechaza out-of-range; el clamp interno se prueba en la acción.
    $draft = app(BuildForm102Draft::class)->handle($this->company, 2026, 9);

    expect($draft->period['dependents'])->toBe(5)
        ->and($draft->caps['global_cap_cents'])->toBe(2_000_000)
        ->and($draft->caps['global_total_cents'])->toBe(3_000_000)
        ->and($draft->caps['excess_cents'])->toBe(1_000_000);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102?year=2026&dependents=9')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('dependents');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102?year=2026&dependents=5')
        ->assertOk()
        ->assertJsonPath('data.period.dependents', 5)
        ->assertJsonPath('data.caps.global_cap_cents', 2_000_000)
        ->assertJsonPath('data.caps.global_total_cents', 3_000_000)
        ->assertJsonPath('data.caps.excess_cents', 1_000_000);
});

it('devuelve un borrador vacío cuando no hay topes ni gastos', function (): void {
    $company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919002',
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$company->public_id.'/form-102?year=2030')
        ->assertOk()
        ->assertJsonCount(0, 'data.lines')
        ->assertJsonPath('data.caps.global_cap_cents', 0)
        ->assertJsonPath('data.caps.baskets', null);
});

it('valida los parámetros del borrador', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102?year=1999&dependents=6')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['year', 'dependents']);
});

it('persiste el borrador como declaración versionada y la recupera', function (): void {
    form102ClassifiedItem($this->education, 1_000_000);

    $created = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102', [
            'year' => 2026,
            'dependents' => 1,
        ])
        ->assertCreated()
        ->assertJsonPath('data.form_code', '102')
        ->assertJsonPath('data.month', 12)
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.status', 'draft')
        ->json('data.id');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102/declaration?year=2026')
        ->assertOk()
        ->assertJsonPath('data.id', $created)
        ->assertJsonPath('data.history.0.to_status', 'draft')
        ->assertJsonPath('data.history.0.user_name', $this->owner->name);

    // Regenerar un borrador abierto reutiliza la versión 1.
    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102', ['year' => 2026])
        ->assertCreated()
        ->assertJsonPath('data.id', $created)
        ->assertJsonPath('data.version', 1);

    expect(TaxDeclaration::query()->where('form_code', '102')->count())->toBe(1);
});

it('devuelve null cuando no hay declaración guardada', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102/declaration?year=2026')
        ->assertOk()
        ->assertJsonPath('data', null);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102/declaration?year=1999')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('year');
});

it('exige motivo para regenerar una declaración bloqueada y crea la versión siguiente', function (): void {
    $declaration = TaxDeclaration::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'form_code' => '102',
        'year' => 2026,
        'month' => 12,
        'version' => 1,
        'status' => DeclarationStatus::Filed,
        'payload' => [],
        'created_by' => $this->owner->id,
    ]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102', ['year' => 2026])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102', [
            'year' => 2026,
            'reason' => 'Corrección de gastos',
        ])
        ->assertCreated()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.supersedes_id', $declaration->id);

    expect($declaration->fresh()->status)->toBe(DeclarationStatus::Superseded)
        ->and($response->json('data.history.0.reason'))->toBe('Corrección de gastos');
});

it('recorre el ciclo de vida del 102 y rechaza transiciones inválidas', function (): void {
    $declaration = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102', ['year' => 2026])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102/'.$declaration.'/submit')
        ->assertOk()
        ->assertJsonPath('data.status', 'in_review');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102/'.$declaration.'/request-changes', [
            'reason' => 'Ajustar cargas',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'draft');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102/'.$declaration.'/file')
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102/'.$declaration.'/submit')
        ->assertOk();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102/'.$declaration.'/approve')
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102/'.$declaration.'/file', [
            'filed_reference' => '102-2026-0001',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'filed')
        ->assertJsonPath('data.filed_reference', '102-2026-0001');
});

it('no permite operar declaraciones de otra empresa', function (): void {
    $declaration = TaxDeclaration::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'form_code' => '102',
        'year' => 2026,
        'month' => 12,
        'version' => 1,
        'status' => DeclarationStatus::Draft,
        'payload' => [],
    ]);

    $other = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919003',
    ]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$other->public_id.'/form-102/'.$declaration->id.'/submit')
        ->assertNotFound();
});

it('niega al asistente escribir el 102 y lee el de otra empresa del mismo tenant', function (): void {
    $assistant = form102User($this->tenant, MembershipRole::Assistant);
    $other = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919004',
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$other->public_id.'/form-102')
        ->assertOk()
        ->assertJsonPath('data.company.public_id', $other->public_id);

    // El asistente solo lee; generar/regenerar la declaración exige aprobación.
    $this->actingAs($assistant)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-102')
        ->assertOk();

    $this->actingAs($assistant)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-102', ['year' => 2026])
        ->assertForbidden();
});

function form102User(Tenant $tenant, MembershipRole $role): User
{
    $user = User::factory()->create();

    $created = Role::firstOrCreate([
        'name' => $role->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]);

    $user->assignRole($created);

    return $user;
}
