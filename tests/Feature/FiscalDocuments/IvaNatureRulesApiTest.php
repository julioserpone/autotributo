<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\FiscalDocuments\Actions\ApplyIvaNatureRules;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Domain\Sri\Actions\PersistSriFiscalDocument;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\Support\Sri\AccessKeyFactory;

uses(RefreshDatabase::class);

function ruleUser(Tenant $tenant, MembershipRole $membershipRole): User
{
    $role = Role::firstOrCreate([
        'name' => $membershipRole->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]);
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function ruleDocument(Company $company, string $direction = FiscalDocument::DIRECTION_RECEIVED, string $issueDate = '2026-09-10'): FiscalDocument
{
    return FiscalDocument::factory()->create([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'document_type' => $direction === FiscalDocument::DIRECTION_ISSUED ? '01' : '01',
        'direction' => $direction,
        'issue_date' => $issueDate,
        'issuer_ruc' => $direction === FiscalDocument::DIRECTION_ISSUED ? $company->ruc : '1758871873001',
        'subtotal_cents' => 10_000,
        'tax_cents' => 1_500,
        'total_cents' => 11_500,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function ruleItem(FiscalDocument $document, int $lineNumber, string $mainCode = 'COAD_001', string $description = 'Servicio de consultoría', array $overrides = []): FiscalDocumentItem
{
    return FiscalDocumentItem::query()->create([
        'tenant_id' => $document->tenant_id,
        'fiscal_document_id' => $document->id,
        'line_number' => $lineNumber,
        'description' => $description,
        'normalized_description' => mb_strtoupper($description),
        'main_code' => $mainCode,
        'quantity' => 1,
        'unit_price' => 100,
        'discount' => 0,
        'subtotal_cents' => 10_000,
        'total_cents' => 11_500,
        'classification_status' => 'pending',
        ...$overrides,
    ]);
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'iva-nature-rules-test']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = ruleUser($this->tenant, MembershipRole::Owner);
    $this->accountant = ruleUser($this->tenant, MembershipRole::Accountant);
    $this->assistant = ruleUser($this->tenant, MembershipRole::Assistant);
    $this->viewer = ruleUser($this->tenant, MembershipRole::Viewer);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919001',
    ]);

    $this->period = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 9,
        'status' => 'open',
        'opened_at' => now(),
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('crea una regla, la lista y la aplica a líneas pendientes abiertas', function (): void {
    $purchase = ruleDocument($this->company);
    $first = ruleItem($purchase, 1, 'COAD_001');
    $other = ruleItem($purchase, 2, 'OTRO_001');

    $secondPurchase = ruleDocument($this->company);
    $second = ruleItem($secondPurchase, 1, 'COAD_001');

    $sales = ruleDocument($this->company, FiscalDocument::DIRECTION_ISSUED);
    $salesItem = ruleItem($sales, 1, 'COAD_001');

    $response = $this->actingAs($this->accountant)
        ->postJson('/api/v1/iva-nature-rules', [
            'direction' => 'purchases',
            'match_type' => 'main_code',
            'pattern' => ' coad_001 ',
            'iva_nature' => 'general_with_credit',
            'apply_pending' => true,
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.direction', 'purchases')
        ->assertJsonPath('data.match_type', 'main_code')
        ->assertJsonPath('data.pattern', 'COAD_001')
        ->assertJsonPath('data.iva_nature', 'general_with_credit')
        ->assertJsonPath('data.iva_nature_label', 'Gravado general con derecho a crédito')
        ->assertJsonPath('data.created_by.id', $this->accountant->id)
        ->assertJsonPath('meta.created', true)
        ->assertJsonPath('meta.applied', 2)
        ->assertJsonPath('meta.skipped_locked', 0);

    $rule = IvaNatureRule::query()->firstOrFail();

    expect($first->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($first->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_CONFIRMED)
        ->and($first->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE)
        ->and($first->iva_nature_rule_id)->toBe($rule->id)
        ->and($first->iva_nature_reviewed_by)->toBe($this->accountant->id)
        ->and($second->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($other->refresh()->iva_nature)->toBeNull()
        ->and($salesItem->refresh()->iva_nature)->toBeNull();

    expect(AuditLog::query()->where('event', 'iva_nature_rule.created')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'fiscal_document.iva_nature_rule_applied')->count())->toBe(2)
        ->and(PeriodAggregate::query()
            ->where('fiscal_period_id', $this->period->id)
            ->where('iva_nature', 'general_with_credit')
            ->exists())->toBeTrue();

    $this->actingAs($this->viewer)
        ->getJson('/api/v1/iva-nature-rules?direction=purchases')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $rule->id);

    $this->actingAs($this->viewer)
        ->getJson('/api/v1/iva-nature-rules?direction=sales')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('crea la regla desde la confirmación de una línea y reporta su efecto', function (): void {
    $document = ruleDocument($this->company);
    $line = ruleItem($document, 1, 'COAD_001');
    $otherLine = ruleItem($document, 2, 'COAD_001');
    $unrelated = ruleItem($document, 3, 'OTRO_001');

    $response = $this->actingAs($this->accountant)
        ->patchJson('/api/v1/fiscal_documents/'.$document->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general_with_credit',
            'note' => 'Revisado contra sustento.',
            'create_rule' => true,
        ]);

    $response->assertOk()
        ->assertJsonPath('data.iva_nature.value', 'general_with_credit')
        ->assertJsonPath('data.iva_nature.status', 'confirmed')
        ->assertJsonPath('data.iva_nature.source', 'manual')
        ->assertJsonPath('meta.iva_nature_rule.pattern', 'COAD_001')
        ->assertJsonPath('meta.rule_created', true)
        ->assertJsonPath('meta.rule_applied', 1);

    $rule = IvaNatureRule::query()->firstOrFail();

    expect($line->refresh()->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_MANUAL)
        ->and($line->iva_nature_rule_id)->toBeNull()
        ->and($otherLine->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($otherLine->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE)
        ->and($otherLine->iva_nature_rule_id)->toBe($rule->id)
        ->and($unrelated->refresh()->iva_nature)->toBeNull();
});

it('crea una regla por descripción normalizada exacta si la línea no tiene código', function (): void {
    $document = ruleDocument($this->company);
    $line = ruleItem($document, 1, '', 'Pan   Integral', [
        'main_code' => null,
        'normalized_description' => 'PAN INTEGRAL',
    ]);
    $other = ruleItem($document, 2, '', 'pan integral', [
        'main_code' => null,
        'normalized_description' => 'PAN INTEGRAL',
    ]);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$document->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general_with_credit',
            'create_rule' => true,
        ])
        ->assertOk()
        ->assertJsonPath('meta.iva_nature_rule.match_type', 'description')
        ->assertJsonPath('meta.iva_nature_rule.pattern', 'PAN INTEGRAL')
        ->assertJsonPath('meta.rule_applied', 1);

    expect($other->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($other->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE)
        ->and((int) $other->iva_nature_rule_id)->toBe((int) IvaNatureRule::query()->value('id'))
        ->and($line->refresh()->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_MANUAL)
        ->and($line->iva_nature_rule_id)->toBeNull();
});

it('actualiza la regla existente y solo aplica a pendientes al cambiar la naturaleza', function (): void {
    $rule = IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => 'COAD_001',
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->owner->id,
    ]);

    $document = ruleDocument($this->company);
    $confirmedByRule = ruleItem($document, 1, 'COAD_001', overrides: [
        'iva_nature' => 'general_with_credit',
        'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_CONFIRMED,
        'iva_nature_source' => FiscalDocumentItem::SOURCE_RULE,
        'iva_nature_rule_id' => $rule->id,
    ]);
    $pending = ruleItem($document, 2, 'COAD_001');

    $this->actingAs($this->accountant)
        ->postJson('/api/v1/iva-nature-rules', [
            'direction' => 'purchases',
            'match_type' => 'main_code',
            'pattern' => 'coad_001',
            'iva_nature' => 'general_without_credit',
            'apply_pending' => true,
        ])
        ->assertOk()
        ->assertJsonPath('meta.created', false)
        ->assertJsonPath('meta.applied', 1)
        ->assertJsonPath('data.iva_nature', 'general_without_credit');

    expect(IvaNatureRule::query()->count())->toBe(1)
        ->and($rule->refresh()->iva_nature)->toBe('general_without_credit')
        ->and($confirmedByRule->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($pending->refresh()->iva_nature)->toBe('general_without_credit')
        ->and(AuditLog::query()->where('event', 'iva_nature_rule.updated')->exists())->toBeTrue();
});

it('exige rules.manage para crear o aplicar reglas y valida la naturaleza', function (): void {
    $document = ruleDocument($this->company);
    $item = ruleItem($document, 1, 'COAD_001');

    $this->actingAs($this->assistant)
        ->postJson('/api/v1/iva-nature-rules', [
            'direction' => 'purchases',
            'match_type' => 'main_code',
            'pattern' => 'COAD_001',
            'iva_nature' => 'general_with_credit',
        ])
        ->assertForbidden();

    $this->actingAs($this->assistant)
        ->patchJson('/api/v1/fiscal_documents/'.$document->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general_with_credit',
            'create_rule' => true,
        ])
        ->assertForbidden();

    expect($item->refresh()->iva_nature)->toBeNull()
        ->and(IvaNatureRule::query()->count())->toBe(0);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/iva-nature-rules', [
            'direction' => 'purchases',
            'match_type' => 'main_code',
            'pattern' => 'COAD_001',
            'iva_nature' => 'general',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['iva_nature']);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/iva-nature-rules', [
            'direction' => 'purchases',
            'match_type' => 'main_code',
            'pattern' => '   ',
            'iva_nature' => 'general_with_credit',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['pattern']);
});

it('respeta el período cerrado al aplicar una regla y lo reporta', function (): void {
    $openDocument = ruleDocument($this->company, issueDate: '2026-09-10');
    $openItem = ruleItem($openDocument, 1);

    $closedDocument = ruleDocument($this->company, issueDate: '2026-10-10');
    $closedItem = ruleItem($closedDocument, 1);

    FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 10,
        'status' => 'closed',
        'opened_at' => now(),
        'locked_at' => now(),
    ]);

    $rule = IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => 'COAD_001',
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->owner->id,
    ]);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/iva-nature-rules/'.$rule->id.'/apply')
        ->assertOk()
        ->assertJsonPath('data.applied', 1)
        ->assertJsonPath('data.documents', 1)
        ->assertJsonPath('data.skipped_locked', 1);

    expect($openItem->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($closedItem->refresh()->iva_nature)->toBeNull()
        ->and($closedItem->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_PENDING);
});

it('elimina una regla sin revertir las líneas ya confirmadas y deja auditoría', function (): void {
    $document = ruleDocument($this->company);
    $item = ruleItem($document, 1);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/iva-nature-rules', [
            'direction' => 'purchases',
            'match_type' => 'main_code',
            'pattern' => 'COAD_001',
            'iva_nature' => 'general_with_credit',
            'apply_pending' => true,
        ])
        ->assertCreated();

    $rule = IvaNatureRule::query()->firstOrFail();

    $this->actingAs($this->assistant)
        ->deleteJson('/api/v1/iva-nature-rules/'.$rule->id)
        ->assertForbidden();

    $this->actingAs($this->owner)
        ->deleteJson('/api/v1/iva-nature-rules/'.$rule->id)
        ->assertNoContent();

    $item->refresh();

    expect(IvaNatureRule::query()->count())->toBe(0)
        ->and($item->iva_nature)->toBe('general_with_credit')
        ->and($item->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE)
        ->and($item->iva_nature_rule_id)->toBeNull()
        ->and(AuditLog::query()->where('event', 'iva_nature_rule.deleted')->exists())->toBeTrue();
});

it('aplica la regla automáticamente al importar un comprobante', function (): void {
    $key = AccessKeyFactory::make();
    $xml = str_replace('{{CLAVE}}', $key, (string) file_get_contents(
        __DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml',
    ));

    $parser = app(SriFiscalDocumentParser::class);
    $parsed = $parser->parse($xml);
    $first = $parsed->items[0];

    expect($first->mainCode)->not->toBeNull();

    IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => mb_strtoupper(trim((string) $first->mainCode)),
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->accountant->id,
    ]);

    $result = app(PersistSriFiscalDocument::class)->handle($this->company, $parsed, $xml);

    $imported = $result->fiscal_document->items()->where('line_number', 1)->firstOrFail();

    expect($imported->iva_nature)->toBe('general_with_credit')
        ->and($imported->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_CONFIRMED)
        ->and($imported->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE);
});

it('no aplica reglas al importar si el período está cerrado', function (): void {
    $key = AccessKeyFactory::make();
    $xml = str_replace('{{CLAVE}}', $key, (string) file_get_contents(
        __DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml',
    ));

    $parser = app(SriFiscalDocumentParser::class);
    $parsed = $parser->parse($xml);
    $issueDate = Carbon::parse($parsed->issueDate);

    $this->period->forceFill([
        'status' => 'closed',
        'locked_at' => now(),
    ])->save();

    IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => mb_strtoupper(trim((string) $parsed->items[0]->mainCode)),
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->accountant->id,
    ]);

    $result = app(PersistSriFiscalDocument::class)->handle($this->company, $parsed, $xml);
    $imported = $result->fiscal_document->items()->where('line_number', 1)->firstOrFail();

    expect($imported->iva_nature)->toBeNull()
        ->and($imported->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_PENDING);
});

it('prioriza una regla por código sobre una por descripción', function (): void {
    $document = ruleDocument($this->company);
    $item = ruleItem($document, 1, 'COAD_001', 'Servicio de consultoría');

    IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'description',
        'pattern' => 'SERVICIO DE CONSULTORIA',
        'iva_nature' => 'general_without_credit',
        'is_active' => true,
        'created_by' => $this->owner->id,
    ]);
    $codeRule = IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => 'COAD_001',
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->owner->id,
    ]);

    app(ApplyIvaNatureRules::class)->forDocument($document, refresh: false);

    expect($item->refresh()->iva_nature)->toBe('general_with_credit')
        ->and($item->iva_nature_rule_id)->toBe($codeRule->id);
});

it('no expone ni modifica reglas de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['slug' => 'other-iva-rules']);
    app(TenantContext::class)->initialize($otherTenant);
    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '0990000028001',
    ]);
    $otherDocument = ruleDocument($otherCompany);
    $otherItem = ruleItem($otherDocument, 1);

    app(TenantContext::class)->initialize($this->tenant);

    $otherRule = IvaNatureRule::query()->withoutGlobalScopes()->create([
        'tenant_id' => $otherTenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => 'COAD_001',
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->owner->id,
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/iva-nature-rules')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/iva-nature-rules/'.$otherRule->id.'/apply')
        ->assertNotFound();

    $this->actingAs($this->owner)
        ->deleteJson('/api/v1/iva-nature-rules/'.$otherRule->id)
        ->assertNotFound();

    expect($otherItem->refresh()->iva_nature)->toBeNull();
});

it('conserva el origen rule al reimportar un comprobante', function (): void {
    $key = AccessKeyFactory::make();
    $xml = str_replace('{{CLAVE}}', $key, (string) file_get_contents(
        __DIR__.'/../../Fixtures/xml/fiscal_document/factura.xml',
    ));

    $parser = app(SriFiscalDocumentParser::class);
    $parsed = $parser->parse($xml);

    $rule = IvaNatureRule::query()->create([
        'tenant_id' => $this->tenant->id,
        'direction' => 'purchases',
        'match_type' => 'main_code',
        'pattern' => mb_strtoupper(trim((string) $parsed->items[0]->mainCode)),
        'iva_nature' => 'general_with_credit',
        'is_active' => true,
        'created_by' => $this->owner->id,
    ]);

    $first = app(PersistSriFiscalDocument::class)->handle($this->company, $parsed, $xml);
    $item = $first->fiscal_document->items()->where('line_number', 1)->firstOrFail();

    expect($item->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE)
        ->and($item->iva_nature_rule_id)->toBe($rule->id);

    $second = app(PersistSriFiscalDocument::class)->handle($this->company, $parsed, $xml, force: true);
    $reimported = $second->fiscal_document->items()->where('line_number', 1)->firstOrFail();

    expect($reimported->iva_nature)->toBe('general_with_credit')
        ->and($reimported->iva_nature_source)->toBe(FiscalDocumentItem::SOURCE_RULE)
        ->and($reimported->iva_nature_rule_id)->toBe($rule->id);
});
