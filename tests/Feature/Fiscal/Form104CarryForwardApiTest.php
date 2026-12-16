<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Support\Form104CarryForward;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * @param  list<array<string, mixed>>  $lines
 * @return array<string, mixed>
 */
function carryLine(array $lines, string $field): array
{
    foreach ($lines as $line) {
        if ($line['field'] === $field) {
            return $line;
        }
    }

    throw new RuntimeException("Campo {$field} no presente en el borrador.");
}

/**
 * Crea una declaración 104 cerrada con los casilleros indicados.
 *
 * @param  array<string, int|null>  $valueByField  Valor en centavos; `null`
 *                                                 deja el casillero sin fuente (`unavailable`, sin override).
 */
function carryDeclaration(
    object $test,
    int $year,
    int $month,
    array $valueByField,
    DeclarationStatus $status = DeclarationStatus::Approved,
    string $periodKind = 'monthly',
    int $version = 1,
): TaxDeclaration {
    $lines = [];

    foreach ($valueByField as $field => $value) {
        $lines[] = [
            'field' => $field,
            'line_code' => $field,
            'value_cents' => $value,
            'unavailable' => $value === null,
            'overridden' => false,
        ];
    }

    return TaxDeclaration::query()->create([
        'tenant_id' => $test->tenant->id,
        'company_id' => $test->company->id,
        'form_code' => '104',
        'year' => $year,
        'month' => $month,
        'period_kind' => $periodKind,
        'version' => $version,
        'status' => $status,
        'payload' => ['lines' => $lines],
        'checksum' => str_repeat('a', 64),
        'created_by' => $test->owner->id,
    ]);
}

function carryUser(Tenant $tenant, MembershipRole $role): User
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

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-carry']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = carryUser($this->tenant, MembershipRole::Owner);
    $this->accountant = carryUser($this->tenant, MembershipRole::Accountant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919001',
    ]);

    app(SyncFiscalCatalogs::class)->handle();

    $this->period = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 10,
        'status' => 'open',
        'opened_at' => now(),
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);

    PeriodAggregate::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'fiscal_period_id' => $this->period->id,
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
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

function carryDraftUrl(Company $company, string $query = ''): string
{
    return '/api/v1/companies/'.$company->public_id.'/form-104?year=2026&month=10'.$query;
}

it('arrastra 483, 605, 606, 607 y 608 desde la declaración cerrada anterior', function (): void {
    carryDeclaration($this, 2026, 9, [
        '485' => 4_500,
        '615' => 20_000,
        '617' => 3_000,
        '618' => 1_500,
        '619' => 700,
    ]);

    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'completed')
        ->assertJsonPath('data.carry_forward.period_label', 'Septiembre 2026')
        ->assertJsonPath('data.carry_forward.fields.483.value_cents', 4_500)
        ->assertJsonPath('data.carry_forward.fields.605.value_cents', 20_000)
        ->assertJsonPath('data.carry_forward.fields.606.value_cents', 3_000)
        ->assertJsonPath('data.carry_forward.fields.607.value_cents', 1_500)
        ->assertJsonPath('data.carry_forward.fields.608.value_cents', 700);

    $lines = $response->json('data.lines');

    foreach (['483' => '485', '605' => '615', '606' => '617', '607' => '618', '608' => '619'] as $field => $source) {
        $line = carryLine($lines, (string) $field);
        expect($line['readonly'] ?? false)->toBeTrue()
            ->and($line['carry_forward']['source_field'])->toBe($source)
            ->and($line['unavailable'])->toBeFalse();
    }

    // El 483 entra en el total liquidable del mes (499 = 483 + 484).
    $lines483 = carryLine($lines, '483');
    $lines484 = carryLine($lines, '484');
    $lines499 = carryLine($lines, '499');
    expect($lines483['value_cents'])->toBe(4_500)
        ->and($lines499['value_cents'])->toBe($lines483['value_cents'] + $lines484['value_cents']);
});

it('no asume cero cuando no hay declaración cerrada anterior', function (): void {
    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'pending')
        ->assertJsonPath('data.carry_forward.fields.483.value_cents', null);

    $lines = $response->json('data.lines');

    foreach (Form104CarryForward::fields() as $field) {
        $line = carryLine($lines, (string) $field);
        expect($line['value_cents'])->toBeNull()
            ->and($line['unavailable'])->toBeTrue();
    }
});

it('ignora borradores, declaraciones en revisión y versiones reemplazadas', function (): void {
    carryDeclaration($this, 2026, 9, ['485' => 999, '615' => 999], DeclarationStatus::Draft, version: 1);
    carryDeclaration($this, 2026, 9, ['485' => 888, '615' => 888], DeclarationStatus::InReview, version: 2);
    carryDeclaration($this, 2026, 9, ['485' => 777, '615' => 777], DeclarationStatus::Superseded, version: 3);

    $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'pending')
        ->assertJsonPath('data.carry_forward.fields.483.value_cents', null);
});

it('toma la declaración presentada como fuente igual que la aprobada', function (): void {
    carryDeclaration($this, 2026, 9, ['485' => 2_000], DeclarationStatus::Filed);

    $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'completed')
        ->assertJsonPath('data.carry_forward.fields.483.value_cents', 2_000);
});

it('deja pendiente un casillero de origen que la declaración anterior no pudo confirmar', function (): void {
    carryDeclaration($this, 2026, 9, [
        '485' => 1_000,
        '615' => null,
        '617' => 500,
        '618' => 0,
        '619' => 0,
    ]);

    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'completed')
        ->assertJsonPath('data.carry_forward.fields.483.status', 'completed')
        ->assertJsonPath('data.carry_forward.fields.605.status', 'pending');

    expect(carryLine($response->json('data.lines'), '483')['value_cents'])->toBe(1_000)
        ->and(carryLine($response->json('data.lines'), '605')['value_cents'])->toBeNull()
        ->and(carryLine($response->json('data.lines'), '606')['value_cents'])->toBe(500);
});

it('usa el período semestral anterior como fuente de un periodo semestral', function (): void {
    carryDeclaration($this, 2026, 1, ['485' => 3_000, '615' => 7_000], DeclarationStatus::Approved, 'semestral');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=7&period_kind=semestral')
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'completed')
        ->assertJsonPath('data.carry_forward.fields.483.value_cents', 3_000)
        ->assertJsonPath('data.carry_forward.fields.605.value_cents', 7_000);
});

it('no copia el arrastre de otra empresa del mismo tenant', function (): void {
    carryDeclaration($this, 2026, 9, ['485' => 4_500]);

    $other = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016920001',
    ]);

    $this->actingAs($this->owner)->getJson(carryDraftUrl($other))
        ->assertOk()
        ->assertJsonPath('data.carry_forward.status', 'pending')
        ->assertJsonPath('data.carry_forward.fields.483.value_cents', null);
});

it('no copia el arrastre de otra empresa de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['slug' => 'form-104-carry-other']);

    app(TenantContext::class)->run($otherTenant, function () use ($otherTenant): void {
        $otherOwner = carryUser($otherTenant, MembershipRole::Owner);
        $otherCompany = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '1790016930001',
        ]);

        carryDeclaration($this, 2026, 9, ['485' => 4_500]);

        $this->actingAs($otherOwner)
            ->getJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104?year=2026&month=10')
            ->assertOk()
            ->assertJsonPath('data.carry_forward.status', 'pending');
    });
});

it('valida los límites y reglas del SRI en el borrador', function (): void {
    // Escenario base sin incumplimientos: los casilleros pendientes no se
    // comparan como si fueran cero.
    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))->assertOk();
    expect($response->json('data.validation_findings'))->toBe([]);

    // 802 > 731: se confirma 802 por encima de las retenciones practicadas.
    $this->actingAs($this->accountant)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/802', [
            'year' => 2026,
            'month' => 10,
            'value_cents' => 1_000,
            'reason' => 'Compensación con retenciones del período.',
        ])
        ->assertOk();

    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))->assertOk();
    $codes = array_column($response->json('data.validation_findings'), 'code');

    // 731 tiene valor calculado (0) y 802 = 1.000, así que pull 802 ≤ 731.
    expect($codes)->toContain('limit_exceeded');

    // 601/602 mutuamente excluyentes: ambos confirmados por encima de cero.
    $this->actingAs($this->accountant)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/601', [
            'year' => 2026,
            'month' => 10,
            'value_cents' => 5_000,
            'reason' => 'Impuesto causado.',
        ])
        ->assertOk();
    $this->actingAs($this->accountant)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/602', [
            'year' => 2026,
            'month' => 10,
            'value_cents' => 5_000,
            'reason' => 'Crédito aplicable.',
        ])
        ->assertOk();

    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))->assertOk();
    $codes = array_column($response->json('data.validation_findings'), 'code');

    expect($codes)->toContain('mutually_exclusive')
        ->and($codes)->toContain('limit_exceeded');
});

it('exige declaración sustitutiva cuando hay pago previo 890 y valida ISD 700/702', function (): void {
    $this->actingAs($this->accountant)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/890', [
            'year' => 2026,
            'month' => 10,
            'value_cents' => 9_000,
            'reason' => 'Pago previo de la declaración original.',
        ])
        ->assertOk();

    $response = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))->assertOk();
    $codes = array_column($response->json('data.validation_findings'), 'code');

    expect($codes)->toContain('substitute_paid_required');
});

it('bloquea la aprobación cuando la declaración incumple una validación del SRI', function (): void {
    carryDeclaration($this, 2026, 9, [
        '485' => 1_000,
        '615' => 5_000,
    ]);

    // Se confirma 605 (arrastre del 615) en 5.000 y luego se baja 615 a 100:
    // 605 > 615 dispara la validación.
    $this->actingAs($this->accountant)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/615', [
            'year' => 2026,
            'month' => 10,
            'value_cents' => 100,
            'reason' => 'Ajuste del saldo de crédito.',
        ])
        ->assertOk();

    $draft = $this->actingAs($this->owner)->getJson(carryDraftUrl($this->company))
        ->assertOk()
        ->assertJsonPath('data.validation_findings.0.code', 'limit_exceeded')
        ->assertJsonPath('data.validation_findings.0.field', '605');

    $declaration = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 10,
        ])
        ->assertCreated();

    $this->actingAs($this->accountant)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->json('data.id').'/submit')
        ->assertOk();

    $this->actingAs($this->accountant)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/'.$declaration->json('data.id').'/approve', [
            'reason' => 'Intento de aprobar con validación incumplida.',
        ])
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');

    expect($draft->json('data.validation_findings.0.message'))->toContain('605');
});
