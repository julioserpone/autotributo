<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\IvaDeclarationProfile;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function wizardAggregate(int $tenantId, int $companyId, int $periodId, array $overrides = []): PeriodAggregate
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
        ...$overrides,
    ]);
}

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-wizard']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $ownerRole = Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]);
    $this->owner->assignRole($ownerRole);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1793212211001',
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

    wizardAggregate($this->tenant->id, $this->company->id, $this->period->id);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('responde el cuestionario del paso 2 con las preguntas derivadas bloqueadas', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.period_kind', 'monthly')
        ->assertJsonPath('data.period_label', 'Septiembre 2026')
        ->assertJsonPath('data.month', 9)
        ->assertJsonPath('data.source', 'derived')
        ->assertJsonPath('data.confirmed', false);

    $questions = collect($response->json('data.questions'))->keyBy('key');

    expect($questions)->toHaveCount(11)
        ->and($questions['requires_values']['answer'])->toBeTrue()
        ->and($questions['requires_values']['editable'])->toBeFalse()
        ->and($questions['requires_values']['number'])->toBe('1')
        ->and($questions['requires_values']['parent'])->toBeNull()
        // 1.1 a 1.8 cuelgan de 1; 1.4.1 y 1.4.2 cuelgan de 1.4.
        ->and($questions['foreign_trade_or_fixed_assets']['parent'])->toBe('requires_values')
        ->and($questions['credit_notes']['parent'])->toBe('requires_values')
        ->and($questions['tourism']['parent'])->toBe('requires_values')
        ->and($questions['has_sales']['parent'])->toBe('requires_values')
        ->and($questions['has_purchases']['parent'])->toBe('requires_values')
        ->and($questions['withholdings']['parent'])->toBe('requires_values')
        ->and($questions['construction_materials']['parent'])->toBe('requires_values')
        ->and($questions['substitute_declaration']['parent'])->toBe('requires_values')
        ->and($questions['has_sales']['answer'])->toBeTrue()
        ->and($questions['has_sales']['editable'])->toBeFalse()
        ->and($questions['has_sales']['number'])->toBe('1.4')
        ->and($questions['zero_rate_sales']['number'])->toBe('1.4.1')
        ->and($questions['zero_rate_sales']['parent'])->toBe('has_sales')
        ->and($questions['taxed_sales']['number'])->toBe('1.4.2')
        ->and($questions['taxed_sales']['parent'])->toBe('has_sales')
        ->and($questions['has_purchases']['answer'])->toBeFalse()
        ->and($questions['has_purchases']['editable'])->toBeFalse()
        ->and($questions['taxed_sales']['answer'])->toBeTrue()
        ->and($questions['construction_materials']['answer'])->toBeFalse()
        ->and($questions['construction_materials']['editable'])->toBeTrue()
        ->and($questions['construction_materials']['number'])->toBe('1.7')
        ->and($questions['substitute_declaration']['answer'])->toBeFalse()
        ->and($questions['substitute_declaration']['editable'])->toBeTrue()
        ->and($questions['substitute_declaration']['number'])->toBe('1.8')
        ->and($response->json('data.requires_answers'))->toBeFalse();
});

it('determina automáticamente notas de crédito, retenciones y turismo', function (): void {
    wizardAggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'document_type' => SriDocumentType::CreditNote->value,
        'base_cents' => 20_000,
        'tax_cents' => 3_000,
    ]);
    wizardAggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'document_type' => SriDocumentType::Withholding->value,
        'base_cents' => 0,
        'tax_cents' => 0,
        'retention_cents' => 1_500,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile?year=2026&month=9');

    $questions = collect($response->json('data.questions'))->keyBy('key');

    expect($questions['credit_notes']['answer'])->toBeTrue()
        ->and($questions['credit_notes']['number'])->toBe('1.2')
        ->and($questions['credit_notes']['editable'])->toBeTrue()
        ->and($questions['credit_notes']['suggested'])->toBeTrue()
        ->and($questions['withholdings']['answer'])->toBeTrue()
        ->and($questions['withholdings']['number'])->toBe('1.6')
        ->and($questions['withholdings']['editable'])->toBeTrue();
});

it('guarda el perfil y recalcula la visibilidad de los bloques', function (): void {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile', [
            'year' => 2026,
            'month' => 9,
            'answers' => [
                'construction_materials' => true,
                'tourism' => true,
                'foreign_trade_or_fixed_assets' => true,
            ],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.profile.source', 'confirmed')
        ->assertJsonPath('data.profile.requires_answers', false)
        ->assertJsonPath('data.profile.answers.construction_materials', true)
        ->assertJsonPath('data.profile.answers.tourism', true);

    $lines = collect($response->json('data.lines'))->keyBy('field');

    // Los bloques condicionales se muestran al confirmar el perfil.
    expect($lines['410']['visible'])->toBeTrue()
        ->and($lines['425']['visible'])->toBeTrue()
        ->and($lines['540']['visible'])->toBeTrue()
        ->and($lines['402']['visible'])->toBeTrue()
        ->and($lines['700']['visible'])->toBeTrue()
        // La retención sigue oculta porque no se marcó esa pregunta.
        ->and($lines['721']['visible'])->toBeFalse();

    $profile = IvaDeclarationProfile::query()->sole();

    expect($profile->answers['construction_materials'])->toBeTrue()
        ->and($profile->confirmed_at)->not->toBeNull()
        ->and($profile->confirmed_by)->toBe($this->owner->id);
});

it('guarda 1.7 y 1.8 en «No» por defecto y acepta el cambio del usuario', function (): void {
    $response = $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile', [
            'year' => 2026,
            'month' => 9,
            'answers' => [
                'tourism' => false,
                'construction_materials' => false,
                'substitute_declaration' => true,
            ],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.profile.source', 'confirmed')
        ->assertJsonPath('data.profile.answers.construction_materials', false)
        ->assertJsonPath('data.profile.answers.substitute_declaration', true)
        ->assertJsonPath('data.profile.answers.credit_notes', false);

    expect(IvaDeclarationProfile::query()->count())->toBe(1);
});

it('muestra los casilleros de pago solo cuando la declaración es sustitutiva', function (): void {
    $substituteFields = ['890', '897', '898', '899', '903', '904', '907', '999'];

    $normal = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9')
        ->assertOk()
        ->json('data.lines');

    $normalLines = collect($normal)->keyBy('field');

    foreach ($substituteFields as $field) {
        expect($normalLines[$field]['visible'])->toBeFalse();
    }

    $substitute = $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile', [
            'year' => 2026,
            'month' => 9,
            'answers' => [
                'construction_materials' => true,
                'substitute_declaration' => true,
            ],
        ])
        ->assertOk()
        ->json('data.lines');

    $substituteLines = collect($substitute)->keyBy('field');

    foreach ($substituteFields as $field) {
        expect($substituteLines[$field]['visible'])->toBeTrue();
    }

    // Un casillero de pago previo se puede confirmar en el período abierto.
    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/overrides/890', [
            'year' => 2026,
            'month' => 9,
            'value_cents' => 1_234,
            'reason' => 'Pago previo confirmado con el contribuyente.',
        ])
        ->assertOk();
});

it('recalcula el borrador con el rango del período semestral', function (): void {
    $semester = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 1,
        'period_kind' => PeriodKind::Semestral->value,
        'status' => 'open',
        'opened_at' => now(),
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);

    wizardAggregate($this->tenant->id, $this->company->id, $semester->id, [
        'base_cents' => 250_000,
        'tax_cents' => 37_500,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id
            .'/form-104?year=2026&month=4&period_kind=semestral');

    $response->assertOk()
        ->assertJsonPath('data.period.period_kind', 'semestral')
        ->assertJsonPath('data.period.period_label', 'Primer semestre 2026')
        ->assertJsonPath('data.period.period_number', 1)
        ->assertJsonPath('data.period.month', 1)
        ->assertJsonPath('data.period.from', '2026-01-01')
        ->assertJsonPath('data.period.to', '2026-06-30')
        ->assertJsonPath('data.profile.period_label', 'Primer semestre 2026');

    $lines = collect($response->json('data.lines'))->keyBy('field');

    expect($lines['401']['value_cents'])->toBe(250_000)
        ->and($lines['421']['value_cents'])->toBe(37_500);
});

it('guardar como definitiva aprueba la declaración y bloquea el perfil', function (): void {
    $response = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/finalize', [
            'year' => 2026,
            'month' => 9,
        ]);

    $response->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.period_label', 'Septiembre 2026')
        ->assertJsonPath('data.version', 1);

    $declaration = TaxDeclaration::query()->sole();

    expect($declaration->status->value)->toBe('approved')
        ->and($declaration->locked_at)->not->toBeNull()
        ->and($declaration->period_kind)->toBe(PeriodKind::Monthly)
        // Alta como borrador + revisión + aprobación.
        ->and($declaration->statusEvents()->count())->toBe(3);

    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile', [
            'year' => 2026,
            'month' => 9,
            'answers' => [
                'construction_materials' => false,
            ],
        ])
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://autotributo.com/problems/declaration-lifecycle-violation');
});

it('mantiene declaraciones mensuales y semestrales como períodos distintos', function (): void {
    $semester = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 1,
        'period_kind' => PeriodKind::Semestral->value,
        'status' => 'open',
        'opened_at' => now(),
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);

    wizardAggregate($this->tenant->id, $this->company->id, $semester->id);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/finalize', [
            'year' => 2026,
            'month' => 1,
            'period_kind' => 'semestral',
        ])
        ->assertOk()
        ->assertJsonPath('data.period_kind', 'semestral');

    // El mismo año y mes de inicio con otra periodicidad no colisiona con la
    // clave única de declaraciones.
    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/finalize', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertOk()
        ->assertJsonPath('data.period_kind', 'monthly');

    expect(TaxDeclaration::query()->count())->toBe(2)
        ->and(TaxDeclaration::query()->where('period_kind', 'semestral')->count())->toBe(1)
        ->and(TaxDeclaration::query()->where('period_kind', 'monthly')->count())->toBe(1);
});

it('lista las declaraciones previas con filtros y totales del formulario guardado', function (): void {
    $draft = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated()
        ->json('data');

    $expectedTotal = collect($draft['payload']['lines'])->firstWhere('field', '902')['value_cents'];

    $semester = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2026,
        'month' => 1,
        'period_kind' => PeriodKind::Semestral->value,
        'status' => 'open',
        'opened_at' => now(),
        'aggregation_status' => FiscalPeriod::AGGREGATION_COMPLETED,
        'aggregated_at' => now(),
    ]);

    wizardAggregate($this->tenant->id, $this->company->id, $semester->id);

    $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104/finalize', [
            'year' => 2026,
            'month' => 1,
            'period_kind' => 'semestral',
        ])
        ->assertOk();

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declarations');

    $response->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.period_kind', 'monthly')
        ->assertJsonPath('data.0.period_label', 'Septiembre 2026')
        ->assertJsonPath('data.0.status', 'draft')
        ->assertJsonPath('data.0.editable', true)
        ->assertJsonPath('data.0.total_cents', $expectedTotal)
        ->assertJsonPath('data.1.period_kind', 'semestral')
        ->assertJsonPath('data.1.status', 'approved')
        ->assertJsonPath('data.1.editable', false);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id
            .'/form-104/declarations?status=approved&period_kind=semestral')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.period_label', 'Primer semestre 2026')
        ->assertJsonPath('data.0.status_label', 'Aprobada');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declarations?year=2025')
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('data', []);
});

it('devuelve la foto guardada de una declaración y no cruza empresas', function (): void {
    $draft = $this->actingAs($this->owner)
        ->postJson('/api/v1/companies/'.$this->company->public_id.'/form-104', [
            'year' => 2026,
            'month' => 9,
        ])
        ->assertCreated()
        ->json('data');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/declarations/'.$draft['id'])
        ->assertOk()
        ->assertJsonPath('data.id', $draft['id'])
        ->assertJsonPath('data.period_label', 'Septiembre 2026')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonCount(148, 'data.payload.lines');

    $otherTenant = Tenant::factory()->create(['slug' => 'other-form-104-wizard-list']);

    app(TenantContext::class)->run($otherTenant, function () use ($otherTenant, &$otherCompany): void {
        $otherCompany = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '0990000018003',
        ]);
    });

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104/declarations/'.$draft['id'])
        ->assertNotFound();

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104/declarations')
        ->assertNotFound();
});

it('preselecciona comercio exterior, turismo y retenciones y permite corregirlas', function (): void {
    wizardAggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'sales',
        'document_type' => SriDocumentType::FiscalDocument->value,
        'tax_code' => '2',
        'sri_percentage_code' => '8',
        'rate' => 8,
        'base_cents' => 200_000,
        'tax_cents' => 16_000,
    ]);

    wizardAggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'document_type' => SriDocumentType::Withholding->value,
        'tax_code' => '721',
        'sri_percentage_code' => '',
        'rate' => 15,
        'base_cents' => 100_000,
        'tax_cents' => 0,
        'retention_cents' => 15_000,
    ]);

    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'issue_date' => '2026-09-10',
        'issuer_ruc' => '1793212211001',
        'receiver_ruc' => 'FOREIGN-001',
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile?year=2026&month=9')
        ->assertOk();

    $questions = collect($response->json('data.questions'))->keyBy('key');

    expect($questions['foreign_trade_or_fixed_assets']['answer'])->toBeTrue()
        ->and($questions['foreign_trade_or_fixed_assets']['suggested'])->toBeTrue()
        ->and($questions['foreign_trade_or_fixed_assets']['editable'])->toBeTrue()
        ->and($questions['tourism']['answer'])->toBeTrue()
        ->and($questions['tourism']['suggested'])->toBeTrue()
        ->and($questions['tourism']['editable'])->toBeTrue()
        ->and($questions['withholdings']['answer'])->toBeTrue()
        ->and($questions['withholdings']['suggested'])->toBeTrue()
        ->and($questions['withholdings']['editable'])->toBeTrue()
        // Las derivadas siguen bloqueadas y sin marca de sugerencia.
        ->and($questions['has_sales']['editable'])->toBeFalse()
        ->and($questions['has_sales']['suggested'])->toBeFalse();

    $this->actingAs($this->owner)
        ->putJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile', [
            'year' => 2026,
            'month' => 9,
            'answers' => [
                'construction_materials' => false,
                'foreign_trade_or_fixed_assets' => false,
                'tourism' => false,
                'withholdings' => false,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.profile.answers.foreign_trade_or_fixed_assets', false)
        ->assertJsonPath('data.profile.answers.tourism', false)
        ->assertJsonPath('data.profile.answers.withholdings', false);

    // La corrección del contribuyente prevalece sobre la sugerencia.
    $after = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104/profile?year=2026&month=9')
        ->assertOk();

    $afterQuestions = collect($after->json('data.questions'))->keyBy('key');

    expect($afterQuestions['foreign_trade_or_fixed_assets']['answer'])->toBeFalse()
        ->and($afterQuestions['foreign_trade_or_fixed_assets']['suggestion'])->toBeTrue()
        ->and($afterQuestions['tourism']['answer'])->toBeFalse()
        ->and($afterQuestions['tourism']['suggestion'])->toBeTrue()
        ->and($afterQuestions['withholdings']['answer'])->toBeFalse()
        ->and($afterQuestions['withholdings']['suggestion'])->toBeTrue();
});
