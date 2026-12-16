<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\DeclarationLineEntry;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\Form104LineOverride;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function overrideAggregate(int $tenantId, int $companyId, int $periodId): PeriodAggregate
{
    return PeriodAggregate::query()->create([
        'tenant_id' => $tenantId,
        'company_id' => $companyId,
        'fiscal_period_id' => $periodId,
        'direction' => 'sales',
        'document_type' => SriDocumentType::FiscalDocument->value,
        'tax_code' => '2',
        'sri_percentage_code' => '4',
        'rate' => 15,
        'base_cents' => 100_000,
        'tax_cents' => 15_000,
        'retention_cents' => 0,
        'documents_count' => 1,
        'computed_at' => now(),
    ]);
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-overrides']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $this->owner->assignRole(Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]));

    $this->assistant = User::factory()->create();
    $this->assistant->assignRole(Role::firstOrCreate([
        'name' => MembershipRole::Assistant->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]));

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919001',
    ]);

    app(SyncFiscalCatalogs::class)->handle();

    $this->period = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 9,
        'status' => 'open',
        'opened_at' => now(),
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);

    overrideAggregate($this->tenant->id, $this->company->id, $this->period->id);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * @return array<string, mixed>
 */
function overrideLine(array $lines, string $field): array
{
    foreach ($lines as $line) {
        if ($line['field'] === $field) {
            return $line;
        }
    }

    throw new RuntimeException("Campo {$field} no presente en el borrador.");
}

it('confirma un casillero y devuelve el borrador con el override aplicado', function (): void {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
            'reason' => 'Diferimiento del IVA de ventas a crédito confirmado con el contribuyente.',
        ]);

    $response->assertOk()
        ->assertJsonPath('data.status.editable', true)
        ->assertJsonPath('data.status.overrides_count', 1);

    $line = overrideLine($response->json('data.lines'), '484');

    expect($line['value_cents'])->toBe(7_500)
        ->and($line['overridden'])->toBeTrue()
        ->and($line['requires_signoff'])->toBeFalse()
        ->and($line['unavailable'])->toBeFalse()
        ->and($line['override_reason'])->toBe('Diferimiento del IVA de ventas a crédito confirmado con el contribuyente.')
        ->and($line['note'])->toContain('Valor confirmado por el contador')
        ->and($line['override']['created_by'])->toBe($this->owner->id);

    expect(Form104LineOverride::query()->count())->toBe(1);
});

it('reemplaza el override existente sin duplicar filas', function (): void {
    foreach ([7_500, 8_000] as $cents) {
        $this->actingAs($this->owner)
            ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
                'year' => 2026,
                'month' => 9,
                'value_cents' => $cents,
                'reason' => 'Ajuste confirmado.',
            ])
            ->assertOk();
    }

    $override = Form104LineOverride::query()->firstOrFail();

    expect(Form104LineOverride::query()->count())->toBe(1)
        ->and($override->value_cents)->toBe(8_000)
        ->and($override->updated_by)->toBe($this->owner->id);
});

it('exige motivo para confirmar un casillero', function (): void {
    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');
});

it('retira el override y vuelve al cálculo automático', function (): void {
    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
            'reason' => 'Ajuste confirmado.',
        ])
        ->assertOk();

    $response = $this->actingAs($this->owner)
        ->deleteJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.status.overrides_count', 0);

    $line = overrideLine($response->json('data.lines'), '484');

    expect($line['overridden'])->toBeFalse()
        ->and($line['value_cents'])->toBe(15_000);

    expect(Form104LineOverride::query()->count())->toBe(0)
        ->and(Form104LineOverride::withTrashed()->count())->toBe(1);
});

it('conserva un override en cero como decisión del contador', function (): void {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/483', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 0,
            'reason' => 'No hubo arrastre del mes anterior; se confirma en cero.',
        ]);

    $response->assertOk();

    $line = overrideLine($response->json('data.lines'), '483');

    expect($line['value_cents'])->toBe(0)
        ->and($line['overridden'])->toBeTrue();
});

it('acepta confirmar un casillero gris y rechaza los totales en naranja', function (): void {
    // 425 es una fila gris (casillero no obligatorio del SRI) pero editable.
    $response = $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/425', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 4_200,
            'reason' => 'Base del 5 % confirmada con el contribuyente.',
        ]);

    $response->assertOk();

    $line = overrideLine($response->json('data.lines'), '425');

    expect($line['overridden'])->toBeTrue()
        ->and($line['value_cents'])->toBe(4_200);

    // 902 es un total naranja: el SRI lo calcula y no se edita.
    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/902', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 4_200,
            'reason' => 'No debe permitirse.',
        ])
        ->assertNotFound();
});

it('rechaza confirmar un casillero que no existe en el formulario', function (): void {
    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/123', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 1_000,
            'reason' => 'Prueba.',
        ])
        ->assertNotFound();
});

it('impide confirmar casilleros de un período cerrado', function (): void {
    $this->period->update(['status' => 'locked']);

    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
            'reason' => 'Ajuste confirmado.',
        ])
        ->assertStatus(409);
});

it('no permite que el asistente confirme cifras fiscales', function (): void {
    $this->actingAs($this->assistant)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
            'reason' => 'Ajuste confirmado.',
        ])
        ->assertForbidden();
});

it('devuelve 404 para una empresa de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['slug' => 'overrides-other']);

    app(TenantContext::class)->run($otherTenant, function () use ($otherTenant, &$otherCompany): void {
        $otherCompany = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '0990000018002',
        ]);
    });

    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
            'reason' => 'Ajuste confirmado.',
        ])
        ->assertNotFound();
});

it('persiste el override como fuente manual de la declaración', function (): void {
    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/484', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 7_500,
            'reason' => 'Diferimiento confirmado.',
        ])
        ->assertOk();

    $declaration = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated()
        ->json('data');

    $entry = DeclarationLineEntry::query()
        ->where('tax_declaration_id', $declaration['id'])
        ->where('line_code', '484')
        ->firstOrFail();

    expect($entry->source_type)->toBe('manual_override')
        ->and($entry->amount_cents)->toBe(7_500)
        ->and($entry->source_id)->toBe(Form104LineOverride::query()->firstOrFail()->id)
        ->and($declaration['payload']['lines'][0])->toBeArray();
});
