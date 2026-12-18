<?php

declare(strict_types=1);

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\FiscalDocumentTax;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function ivaDocument(Company $company, string $direction, string $issueDate = '2026-09-10'): FiscalDocument
{
    return FiscalDocument::factory()->create([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'direction' => $direction,
        'issue_date' => $issueDate,
        'issuer_ruc' => $direction === FiscalDocument::DIRECTION_ISSUED ? $company->ruc : '1758871873001',
        'subtotal_cents' => 10_000,
        'tax_cents' => 1_500,
        'total_cents' => 11_500,
    ]);
}

function ivaItem(FiscalDocument $document, int $lineNumber, int $subtotalCents = 10_000): FiscalDocumentItem
{
    return FiscalDocumentItem::query()->create([
        'tenant_id' => $document->tenant_id,
        'fiscal_document_id' => $document->id,
        'line_number' => $lineNumber,
        'description' => "Servicio {$lineNumber}",
        'normalized_description' => "SERVICIO {$lineNumber}",
        'main_code' => "SRV-00{$lineNumber}",
        'quantity' => 1,
        'unit_price' => 100,
        'discount' => 0,
        'subtotal_cents' => $subtotalCents,
        'total_cents' => $subtotalCents + 1_500,
        'classification_status' => 'pending',
    ]);
}

function ivaRole(Tenant $tenant, MembershipRole $membershipRole, User $user): User
{
    $role = Role::firstOrCreate([
        'name' => $membershipRole->value,
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]);
    $user->assignRole($role);

    return $user;
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'iva-nature-test']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = ivaRole($this->tenant, MembershipRole::Owner, User::factory()->create());
    $this->viewer = ivaRole($this->tenant, MembershipRole::Viewer, User::factory()->create());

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

    $this->sales = ivaDocument($this->company, FiscalDocument::DIRECTION_ISSUED);
    $this->salesItem = ivaItem($this->sales, 1);
    $this->salesItemTwo = ivaItem($this->sales, 2, 5_000);

    $this->purchase = ivaDocument($this->company, FiscalDocument::DIRECTION_RECEIVED);
    $this->purchaseItem = ivaItem($this->purchase, 1, 20_000);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('confirma la naturaleza IVA de una línea y deja auditoría', function (): void {
    $response = $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'zero_with_credit',
            'note' => 'Venta con documentos de sustento revisados.',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.line_number', 1)
        ->assertJsonPath('data.iva_nature.value', 'zero_with_credit')
        ->assertJsonPath('data.iva_nature.status', 'confirmed')
        ->assertJsonPath('data.iva_nature.note', 'Venta con documentos de sustento revisados.')
        ->assertJsonPath('data.iva_nature.reviewed_by.id', $this->owner->id)
        ->assertJsonPath('data.iva_nature.reviewed_by.name', $this->owner->name);

    $item = $this->salesItem->refresh();

    expect($item->iva_nature)->toBe('zero_with_credit')
        ->and($item->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_CONFIRMED)
        ->and($item->iva_nature_reviewed_by)->toBe($this->owner->id)
        ->and($item->iva_nature_reviewed_at)->not->toBeNull()
        ->and(AuditLog::query()
            ->where('event', 'fiscal_document_item.iva_nature_confirmed')
            ->where('auditable_id', $item->id)
            ->exists())->toBeTrue();
});

it('rechaza una naturaleza que no corresponde a la dirección del comprobante', function (): void {
    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general_with_credit',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['iva_nature']);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->purchase->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['iva_nature']);

    expect($this->salesItem->refresh()->iva_nature)->toBeNull()
        ->and($this->purchaseItem->refresh()->iva_nature)->toBeNull();
});

it('exige permiso de revisión para capturar la naturaleza IVA', function (): void {
    $this->actingAs($this->viewer)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertForbidden();

    $this->actingAs($this->viewer)
        ->postJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/iva-nature/bulk', [
            'items' => [['line_number' => 1, 'iva_nature' => 'general']],
        ])
        ->assertForbidden();

    expect($this->salesItem->refresh()->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_PENDING);
});

it('bloquea la captura cuando el período está cerrado o bloqueado', function (): void {
    $this->period->forceFill(['status' => 'closed'])->save();

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/period-locked');

    $this->actingAs($this->owner)
        ->postJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/iva-nature/bulk', [
            'items' => [['line_number' => 1, 'iva_nature' => 'general']],
        ])
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/period-locked');

    $this->period->forceFill(['status' => 'open', 'locked_at' => now()])->save();

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertStatus(409);

    expect($this->salesItem->refresh()->iva_nature)->toBeNull();
});

it('bloquea también una captura cuya fecha cae en un período semestral cerrado', function (): void {
    $this->period->forceFill(['status' => 'closed'])->save();

    $semestral = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 7,
        'period_kind' => 'semestral',
        'status' => 'closed',
        'opened_at' => now(),
        'locked_at' => now(),
    ]);

    $novemberDocument = ivaDocument($this->company, FiscalDocument::DIRECTION_ISSUED, '2026-11-05');
    ivaItem($novemberDocument, 1);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$novemberDocument->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertStatus(409);

    expect($semestral->containsDate('2026-11-05'))->toBeTrue();
});

it('confirma un lote y reporta las líneas inexistentes sin abortarlo', function (): void {
    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/iva-nature/bulk', [
            'items' => [
                ['line_number' => 1, 'iva_nature' => 'general'],
                ['line_number' => 9, 'iva_nature' => 'general'],
                ['line_number' => 2, 'iva_nature' => 'five_percent'],
            ],
            'note' => 'Revisión de lote.',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.updated', 2)
        ->assertJsonPath('data.failed.0.id', 9)
        ->assertJsonPath('data.failed.0.reason', 'not_found');

    expect($this->salesItem->refresh()->iva_nature)->toBe('general')
        ->and($this->salesItemTwo->refresh()->iva_nature)->toBe('five_percent')
        ->and($this->salesItem->iva_nature_note)->toBe('Revisión de lote.')
        ->and(AuditLog::query()
            ->where('event', 'fiscal_document_item.iva_nature_confirmed')
            ->count())->toBe(2);
});

it('rechaza un lote con líneas duplicadas o con más de 100 líneas', function (): void {
    $this->actingAs($this->owner)
        ->postJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/iva-nature/bulk', [
            'items' => [
                ['line_number' => 1, 'iva_nature' => 'general'],
                ['line_number' => 1, 'iva_nature' => 'general'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items.0.line_number', 'items.1.line_number']);

    $tooMany = [];
    for ($line = 1; $line <= 101; $line++) {
        $tooMany[] = ['line_number' => $line, 'iva_nature' => 'general'];
    }

    $this->actingAs($this->owner)
        ->postJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/iva-nature/bulk', [
            'items' => $tooMany,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items']);
});

it('recalcula los agregados del período separando la naturaleza de la cabecera', function (): void {
    FiscalDocumentTax::query()->create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $this->sales->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 10_000,
        'amount_cents' => 1_500,
    ]);

    $this->salesItem->taxes()->create([
        'tenant_id' => $this->tenant->id,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 10_000,
        'amount_cents' => 1_500,
    ]);

    $this->sales->items()->whereKey($this->salesItem->id)->update([
        'iva_nature' => 'general',
        'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_CONFIRMED,
        'iva_nature_reviewed_by' => $this->owner->id,
        'iva_nature_reviewed_at' => now(),
    ]);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/2/iva-nature', [
            'iva_nature' => 'not_object',
        ])
        ->assertOk();

    $rows = PeriodAggregate::query()
        ->where('fiscal_period_id', $this->period->id)
        ->where('direction', 'sales')
        ->get();

    $header = $rows->firstWhere('iva_nature', '');
    $general = $rows->firstWhere('iva_nature', 'general');
    $notObject = $rows->firstWhere('iva_nature', 'not_object');

    expect($header)->not->toBeNull()
        ->and($header->tax_code)->toBe('2')
        ->and($header->base_cents)->toBe(10_000)
        ->and($header->tax_cents)->toBe(1_500)
        ->and($general)->not->toBeNull()
        ->and($general->base_cents)->toBe(10_000)
        ->and($general->tax_cents)->toBe(1_500)
        ->and($notObject)->not->toBeNull()
        ->and($notObject->base_cents)->toBe(5_000)
        ->and($notObject->tax_cents)->toBe(0)
        ->and($this->period->refresh()->aggregation_status)->toBe(FiscalPeriod::AGGREGATION_COMPLETED);
});

it('resume la naturaleza IVA por comprobante en el listado y filtra pendientes o completos', function (): void {
    $empty = ivaDocument($this->company, FiscalDocument::DIRECTION_ISSUED, '2026-09-11');

    $first = $this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents')
        ->assertOk();

    $rows = collect($first->json('data'))->keyBy('id');

    expect($rows[$this->sales->public_id]['iva_nature'])->toBe([
        'status' => 'pending',
        'items_total' => 2,
        'confirmed' => 0,
        'pending' => 2,
    ])->and($rows[$this->purchase->public_id]['iva_nature']['status'])->toBe('pending')
        ->and($rows[$empty->public_id]['iva_nature'])->toBe([
            'status' => 'not_applicable',
            'items_total' => 0,
            'confirmed' => 0,
            'pending' => 0,
        ]);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertOk();

    $partial = collect($this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?iva_nature=pending')
        ->assertOk()
        ->json('data'))->pluck('id')->all();

    expect($partial)->toContain($this->sales->public_id)
        ->toContain($this->purchase->public_id)
        ->not->toContain($empty->public_id);

    $partialRow = collect($this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents')
        ->assertOk()
        ->json('data'))->firstWhere('id', $this->sales->public_id);

    expect($partialRow['iva_nature']['status'])->toBe('partial')
        ->and($partialRow['iva_nature']['confirmed'])->toBe(1)
        ->and($partialRow['iva_nature']['pending'])->toBe(1);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/2/iva-nature', [
            'iva_nature' => 'not_object',
        ])
        ->assertOk();

    $complete = collect($this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents?iva_nature=complete')
        ->assertOk()
        ->json('data'))->pluck('id')->all();

    expect($complete)->toBe([$this->sales->public_id]);

    $salesRow = collect($this->actingAs($this->owner)
        ->getJson('/api/v1/fiscal_documents')
        ->assertOk()
        ->json('data'))->firstWhere('id', $this->sales->public_id);

    expect($salesRow['iva_nature'])->toBe([
        'status' => 'complete',
        'items_total' => 2,
        'confirmed' => 2,
        'pending' => 0,
    ]);
});

it('revierte la naturaleza IVA de una línea a pendiente con auditoría y respeta permisos y período', function (): void {
    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
            'note' => 'Captura previa.',
        ])
        ->assertOk();

    $this->actingAs($this->viewer)
        ->deleteJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature')
        ->assertForbidden();

    $response = $this->actingAs($this->owner)
        ->deleteJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/1/iva-nature')
        ->assertOk();

    $response->assertJsonPath('data.iva_nature.value', null)
        ->assertJsonPath('data.iva_nature.status', 'pending')
        ->assertJsonPath('data.iva_nature.source', null)
        ->assertJsonPath('data.iva_nature.note', null)
        ->assertJsonPath('data.iva_nature.reviewed_by', null)
        ->assertJsonPath('data.iva_nature.reviewed_at', null);

    $item = $this->salesItem->refresh();

    expect($item->iva_nature)->toBeNull()
        ->and($item->iva_nature_status)->toBe(FiscalDocumentItem::IVA_NATURE_PENDING)
        ->and($item->iva_nature_source)->toBeNull()
        ->and($item->iva_nature_rule_id)->toBeNull()
        ->and($item->iva_nature_reviewed_by)->toBeNull()
        ->and($item->iva_nature_reviewed_at)->toBeNull()
        ->and(AuditLog::query()
            ->where('event', 'fiscal_document_item.iva_nature_reverted')
            ->where('auditable_id', $item->id)
            ->exists())->toBeTrue();

    $this->period->forceFill(['status' => 'closed'])->save();

    $this->actingAs($this->owner)
        ->deleteJson('/api/v1/fiscal_documents/'.$this->sales->public_id.'/items/2/iva-nature')
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/period-locked');
});

it('no expone ni modifica la naturaleza IVA de un comprobante de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($otherTenant);
    $otherCompany = Company::factory()->create([
        'tenant_id' => $otherTenant->id,
        'ruc' => '0990000028001',
    ]);
    $otherDocument = ivaDocument($otherCompany, FiscalDocument::DIRECTION_ISSUED);
    ivaItem($otherDocument, 1);
    app(TenantContext::class)->initialize($this->tenant);

    $this->actingAs($this->owner)
        ->patchJson('/api/v1/fiscal_documents/'.$otherDocument->public_id.'/items/1/iva-nature', [
            'iva_nature' => 'general',
        ])
        ->assertNotFound();

    $this->actingAs($this->owner)
        ->deleteJson('/api/v1/fiscal_documents/'.$otherDocument->public_id.'/items/1/iva-nature')
        ->assertNotFound();

    $this->actingAs($this->owner)
        ->postJson('/api/v1/fiscal_documents/'.$otherDocument->public_id.'/items/iva-nature/bulk', [
            'items' => [['line_number' => 1, 'iva_nature' => 'general']],
        ])
        ->assertNotFound();

    expect(FiscalDocumentItem::query()
        ->withoutGlobalScopes()
        ->where('fiscal_document_id', $otherDocument->id)
        ->value('iva_nature'))->toBeNull();
});
