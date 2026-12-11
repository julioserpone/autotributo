<?php

declare(strict_types=1);

use App\Domain\Classification\Actions\PreviewClassificationRule;
use App\Domain\Classification\Actions\SyncClassificationRules;
use App\Domain\Classification\Actions\SyncExpenseCategories;
use App\Domain\Classification\Actions\UpdateClassificationRule;
use App\Domain\Classification\Enums\MatchType;
use App\Domain\Classification\Exceptions\ClassificationRuleConflict;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Classification\Policies\ClassificationRulePolicy;
use App\Domain\Classification\Services\ClassificationRuleConflictDetector;
use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Exceptions\TenantContextNotSet;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'rule-coverage']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create(['tenant_id' => $this->tenant->id]);

    app(SyncExpenseCategories::class)->handle();

    $this->categoryId = (int) ExpenseCategory::query()->where('code', 'alimentacion')->value('id');
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function coverageRule(MatchType $type, string $pattern, int $categoryId, array $overrides = []): ClassificationRule
{
    return ClassificationRule::query()->create([
        'name' => 'Regla '.$pattern,
        'priority' => 100,
        'match_type' => $type,
        'pattern' => $pattern,
        'expense_category_id' => $categoryId,
        'is_active' => true,
        ...$overrides,
    ]);
}

function coverageRuleItem(FiscalDocument $fiscal_document, int $line, string $description): FiscalDocumentItem
{
    return FiscalDocumentItem::query()->create([
        'tenant_id' => $fiscal_document->tenant_id,
        'fiscal_document_id' => $fiscal_document->id,
        'line_number' => $line,
        'description' => $description,
        'normalized_description' => mb_strtoupper($description),
    ]);
}

function coverageRuleUser(MembershipRole $role): User
{
    $user = User::factory()->create();

    $user->assignRole(Role::firstOrCreate([
        'name' => $role->value,
        'guard_name' => 'web',
        'tenant_id' => test()->tenant->id,
    ]));

    return $user;
}

it('rechaza la vista previa de una expresión regular inválida', function (): void {
    expect(fn () => app(PreviewClassificationRule::class)->handle([
        'match_type' => MatchType::Regex->value,
        'pattern' => '/[a-/',
    ]))->toThrow(InvalidArgumentException::class, 'La expresión regular de la regla no es válida.');
});

it('limita la vista previa a la empresa indicada y vacía el resultado si no existe', function (): void {
    $ownDocument = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
    ]);
    coverageRuleItem($ownDocument, 1, 'PAN INTEGRAL');

    $otherCompany = Company::factory()->create(['tenant_id' => $this->tenant->id]);
    $foreignDocument = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $otherCompany->id,
    ]);
    coverageRuleItem($foreignDocument, 1, 'PAN DE MOLDE');

    $criteria = [
        'match_type' => MatchType::Contains->value,
        'pattern' => 'PAN',
    ];

    $scoped = app(PreviewClassificationRule::class)->handle([
        ...$criteria,
        'company_id' => $this->company->public_id,
    ]);

    expect($scoped->matchesCount)->toBe(1)
        ->and($scoped->scannedCount)->toBe(1);

    $unknown = app(PreviewClassificationRule::class)->handle([
        ...$criteria,
        'company_id' => 'empresa-inexistente',
    ]);

    expect($unknown->matchesCount)->toBe(0)
        ->and($unknown->scannedCount)->toBe(0)
        ->and($unknown->sample)->toBe([]);
});

it('actualiza tipo y patrón de la regla y recorta el nombre', function (): void {
    $rule = coverageRule(MatchType::Contains, 'PAN', $this->categoryId, ['name' => 'Panadería']);

    $updated = app(UpdateClassificationRule::class)->handle($rule, [
        'name' => '  Pan y bollería  ',
        'match_type' => MatchType::StartsWith->value,
        'pattern' => 'PAN',
    ]);

    expect($updated->name)->toBe('Pan y bollería')
        ->and($updated->match_type)->toBe(MatchType::StartsWith)
        ->and($updated->pattern)->toBe('PAN');

    $reprioritized = app(UpdateClassificationRule::class)->handle($updated, [
        'name' => 'Panadería',
        'priority' => 250,
    ]);

    expect($reprioritized->name)->toBe('Panadería')
        ->and($reprioritized->priority)->toBe(250)
        ->and($reprioritized->pattern)->toBe('PAN');
});

it('rechaza patrones vacíos, regex inválidas y conflictos al actualizar', function (): void {
    $rule = coverageRule(MatchType::Contains, 'PAN', $this->categoryId);

    expect(fn () => app(UpdateClassificationRule::class)->handle($rule, ['pattern' => '   ']))
        ->toThrow(InvalidArgumentException::class, 'El patrón de la regla no puede estar vacío.');

    expect(fn () => app(UpdateClassificationRule::class)->handle($rule, [
        'match_type' => MatchType::Regex->value,
        'pattern' => '/[a-/',
    ]))->toThrow(InvalidArgumentException::class, 'La expresión regular de la regla no es válida.');

    coverageRule(MatchType::Contains, 'PAN INTEGRAL', $this->categoryId);

    expect(fn () => app(UpdateClassificationRule::class)->handle($rule, ['pattern' => 'PAN INTEGRAL']))
        ->toThrow(ClassificationRuleConflict::class);

    $confirmed = app(UpdateClassificationRule::class)->handle($rule, [
        'pattern' => 'PAN INTEGRAL',
        'confirm_conflict' => true,
    ]);

    expect($confirmed->pattern)->toBe('PAN INTEGRAL');
});

it('detecta conflictos según el tipo de coincidencia', function (): void {
    coverageRule(MatchType::Regex, '/pan/i', $this->categoryId);
    coverageRule(MatchType::ProviderRuc, '1790016919001', $this->categoryId);
    coverageRule(MatchType::ItemCode, 'ABC-1', $this->categoryId);
    coverageRule(MatchType::Contains, 'Pan  Integral', $this->categoryId);
    coverageRule(MatchType::Exact, 'OTRO PROVEEDOR', $this->categoryId);

    $detector = app(ClassificationRuleConflictDetector::class);

    expect($detector->detect(MatchType::Regex, '/pan/i', 100))->toHaveCount(1)
        ->and($detector->detect(MatchType::Regex, '/pan/', 100))->toBe([])
        ->and($detector->detect(MatchType::ProviderRuc, '1790016919001', 100))->toHaveCount(1)
        ->and($detector->detect(MatchType::ItemCode, 'abc-1', 100))->toHaveCount(1)
        ->and($detector->detect(MatchType::Contains, 'PAN INTEGRAL', 100))->toHaveCount(1)
        ->and($detector->detect(MatchType::Exact, 'PAN INTEGRAL', 100))->toBe([])
        ->and($detector->detect(MatchType::Contains, '   ', 100))->toBe([])
        ->and($detector->detect(MatchType::Contains, 'PAN INTEGRAL', 10))->toBe([]);
});

it('exige contexto de tenant para consultar reglas', function (): void {
    app(TenantContext::class)->end();

    expect(fn () => ClassificationRule::query()->count())
        ->toThrow(TenantContextNotSet::class);
});

it('permite restaurar una regla propia pero no una global', function (): void {
    $owner = coverageRuleUser(MembershipRole::Owner);
    $policy = new ClassificationRulePolicy;

    $own = coverageRule(MatchType::Contains, 'PROPIA', $this->categoryId);
    $foreign = new ClassificationRule([
        'tenant_id' => null,
        'name' => 'Global',
        'priority' => 100,
        'match_type' => MatchType::Contains,
        'pattern' => 'GLOBAL',
        'expense_category_id' => $this->categoryId,
        'is_active' => true,
    ]);

    expect($policy->restore($owner, $own))->toBeTrue()
        ->and($policy->restore($owner, $foreign))->toBeFalse();
});

it('informa reglas omitidas, actualizadas y restauradas al sincronizar', function (): void {
    // Sin la categoría no se puede crear la regla: se informa como omitida.
    ExpenseCategory::query()->where('code', 'ferreteria_hogar')->delete();

    $first = app(SyncClassificationRules::class)->handle();

    expect($first['created'])->toBe(13)
        ->and($first['skipped'])->toBe(1);

    $renamed = ClassificationRule::query()
        ->withoutGlobalScopes()
        ->where('pattern', '1790016919001')
        ->sole();
    $renamed->fill(['name' => 'Nombre viejo'])->save();

    $trashed = ClassificationRule::query()
        ->withoutGlobalScopes()
        ->where('pattern', '0990004196001')
        ->sole();
    $trashed->delete();

    $second = app(SyncClassificationRules::class)->handle();

    expect($second['updated'])->toBe(1)
        ->and($second['unchanged'])->toBe(12)
        ->and($second['skipped'])->toBe(1)
        ->and($renamed->fresh()?->name)->toBe('Comisariato La Favorita')
        ->and($trashed->fresh()?->trashed())->toBeFalse();
});
