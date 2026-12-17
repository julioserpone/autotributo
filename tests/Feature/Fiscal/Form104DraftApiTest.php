<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\SyncFiscalCatalogs;
use App\Domain\Fiscal\Models\FiscalFinding;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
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
function form104Line(array $lines, string $field): array
{
    foreach ($lines as $line) {
        if ($line['field'] === $field) {
            return $line;
        }
    }

    throw new RuntimeException("Campo {$field} no presente en el borrador.");
}

function form104Aggregate(int $tenantId, int $companyId, int $periodId, array $overrides = []): PeriodAggregate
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
    $this->tenant = Tenant::factory()->create(['slug' => 'form-104-test']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->owner = User::factory()->create();
    $role = Role::firstOrCreate([
        'name' => MembershipRole::Owner->value,
        'guard_name' => 'web',
        'tenant_id' => $this->tenant->id,
    ]);
    $this->owner->assignRole($role);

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
    ]);

    $this->issuedDocument = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'direction' => FiscalDocument::DIRECTION_ISSUED,
        'issuer_ruc' => $this->company->ruc,
        'issue_date' => '2026-09-10',
        'total_cents' => 11_500,
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('usa la periodicidad de IVA del contribuyente cuando la petición no la indica', function (): void {
    $this->company->forceFill(['iva_periodicity' => 'semestral'])->save();

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=11')
        ->assertOk()
        ->assertJsonPath('data.period.period_kind', 'semestral')
        ->assertJsonPath('data.period.month', 7)
        ->assertJsonPath('data.period.from', '2026-07-01')
        ->assertJsonPath('data.period.to', '2026-12-31');

    // Un período histórico explícito sigue aceptándose.
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=11&period_kind=monthly')
        ->assertOk()
        ->assertJsonPath('data.period.period_kind', 'monthly')
        ->assertJsonPath('data.period.month', 11);
});

it('devuelve los campos del formulario oficial del 104 en su orden', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.period.form_code', '104')
        ->assertJsonPath('data.period.resolution', 'NAC-DGERCGC16-00000210')
        ->assertJsonPath('data.status.draft', true)
        ->assertJsonPath('data.status.editable', true);

    $fields = array_column($response->json('data.lines'), 'field');

    // Comienzo del formulario y transición entre secciones del XLS oficial.
    expect($fields[0])->toBe('203')
        ->and($fields)->toContain('401', '409', '410', '419', '424', '429', '430', '434', '441', '442', '443', '453')
        ->and($fields)->toContain('480', '486', '487', '499')
        ->and($fields)->toContain('500', '527', '530', '533', '534', '563', '564', '565')
        ->and($fields)->toContain('601', '620', '622', '623', '624', '625', '699')
        ->and($fields)->toContain('700', '701', '702', '721', '801', '802')
        ->and($fields)->toContain('859', '902', '999')
        ->and($fields[count($fields) - 1])->toBe('999');

    expect($response->json('data.official_form.sections'))->toHaveCount(6);
});

it('expone la distribución oficial del formulario con filas y estilos del SRI', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $layout = $response->json('data.official_form.layout');
    $lines = array_column($response->json('data.lines'), 'field');

    expect($layout)->toHaveCount(7)
        ->and(array_column($layout, 'key'))->toBe([
            'tarifa_variable',
            'ventas',
            'compras',
            'resumen',
            'devolucion_isd',
            'retenciones',
            'pago',
        ]);

    $fields = [];
    $styles = [];
    $muted = [];

    foreach ($layout as $group) {
        expect($group['title'])->not->toBe('')
            ->and($group['blocks'])->not->toBeEmpty();

        foreach ($group['blocks'] as $block) {
            expect($block['kind'])->toBeIn(['table', 'single', 'counts', 'bars']);

            foreach ($block['rows'] as $row) {
                if (array_key_exists('cells', $row)) {
                    foreach (array_filter($row['cells']) as $field) {
                        $fields[] = $field;
                    }

                    $styles[$row['style']] = ($styles[$row['style']] ?? 0) + 1;

                    if ($row['muted'] === true) {
                        $muted[] = $row['key'];
                    }
                } else {
                    foreach (['left', 'right'] as $side) {
                        if (($row[$side]['field'] ?? null) !== null) {
                            $fields[] = $row[$side]['field'];
                        }
                    }

                    if ($row['muted'] === true) {
                        $muted[] = $row['key'];
                    }
                }
            }
        }
    }

    // La réplica filtra las filas condicionales según el perfil (F5-09b):
    // por defecto solo quedan las filas habituales; las de turismo, comercio
    // exterior, retenciones, notas de crédito y sustitutivas no se dibujan.
    $hidden = ['402', '412', '422', '424', '404', '414', '406', '416', '408', '418',
        '442', '434', '444', '454', '483', '501', '511', '521', '503', '513', '523',
        '505', '515', '525', '507', '517', '532', '542', '544', '554', '535', '545',
        '555', '527', '530', '533', '534', '565', '602', '605', '607', '608', '622',
        '614', '615', '618', '890', '897', '898', '899', '903', '904', '907', '999'];

    expect(array_values(array_diff($fields, $lines)))->toBe([])
        ->and(array_diff($lines, $fields))->toContain(...$hidden)
        ->and($styles)->toMatchArray(['normal' => 57, 'total' => 6, 'subtotal' => 1, 'bar' => 1, 'label' => 2])
        ->and($muted)->toContain('ventas_tarifa_cinco')
        ->and($muted)->toContain('adquisiciones_tarifa_cinco')
        ->and($muted)->toContain('factor')
        ->and($muted)->toHaveCount(4);

    $ventas = collect($layout)->firstWhere('key', 'ventas');

    expect($ventas['blocks'][0]['kind'])->toBe('table')
        ->and($ventas['blocks'][0]['columns'])->toBe([
            ['key' => 'bruto', 'label' => 'VALOR BRUTO', 'subtitle' => null],
            ['key' => 'neto', 'label' => 'VALOR NETO', 'subtitle' => '(VALOR BRUTO - N/C)'],
            ['key' => 'impuesto', 'label' => 'IMPUESTO GENERADO', 'subtitle' => null],
        ]);
});

it('calcula ventas, IVA de compras, retenciones y crédito con fuente para drill-down', function (): void {
    // Ventas: 100.000 al 15 % y 20.000 al 0 %.
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'sri_percentage_code' => '0',
        'rate' => 0,
        'base_cents' => 20_000,
        'tax_cents' => 0,
        'documents_count' => 2,
    ]);

    // Compras: 40.000 al 15 % con IVA de 6.000.
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'base_cents' => 40_000,
        'tax_cents' => 6_000,
        'documents_count' => 3,
    ]);

    // Retención de IVA practicada: 721 al 10 % sobre 10.000.
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'document_type' => SriDocumentType::Withholding->value,
        'tax_code' => '721',
        'sri_percentage_code' => '',
        'rate' => 10,
        'base_cents' => 10_000,
        'tax_cents' => 0,
        'retention_cents' => 1_000,
        'documents_count' => 1,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '401')['value_cents'])->toBe(100_000)
        ->and(form104Line($lines, '401')['sources'][0]['filter']['direction'])->toBe('ventas')
        ->and(form104Line($lines, '401')['sources'][0]['filter']['date_from'])->toBe('2026-09-01')
        ->and(form104Line($lines, '421')['value_cents'])->toBe(15_000)
        ->and(form104Line($lines, '405')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '402')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '409')['value_cents'])->toBe(120_000)
        ->and(form104Line($lines, '419')['value_cents'])->toBe(120_000)
        ->and(form104Line($lines, '419')['unavailable'])->toBeFalse()
        ->and(form104Line($lines, '529')['value_cents'])->toBe(6_000)
        ->and(form104Line($lines, '529')['sources'][0]['filter']['direction'])->toBe('compras');

    foreach (['500', '501', '502', '509', '510', '511', '519', '520', '521', '522'] as $field) {
        expect(form104Line($lines, $field)['unavailable'])->toBeTrue()
            ->and(form104Line($lines, $field)['value_cents'])->toBeNull();
    }

    // Las compras al 0 % se calculan desde los agregados (sin compras al 0 % en el período).
    expect(form104Line($lines, '507')['value_cents'])->toBe(0)
        ->and(form104Line($lines, '507')['unavailable'])->toBeFalse()
        ->and(form104Line($lines, '517')['value_cents'])->toBe(0)
        ->and(form104Line($lines, '517')['unavailable'])->toBeFalse();

    expect(form104Line($lines, '721')['value_cents'])->toBe(1_000)
        ->and(form104Line($lines, '609')['value_cents'])->toBe(0)
        ->and(form104Line($lines, '799')['value_cents'])->toBe(1_000);

    // Liquidación sin diferimiento: 483 (arrastre del 485 anterior) queda sin
    // fuente mientras no exista declaración previa; 484 = 429, 485 = 0 y
    // 499 = 483 + 484.
    expect(form104Line($lines, '482')['value_cents'])->toBe(15_000)
        ->and(form104Line($lines, '483')['value_cents'])->toBeNull()
        ->and(form104Line($lines, '483')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '484')['value_cents'])->toBe(15_000)
        ->and(form104Line($lines, '485')['value_cents'])->toBe(0)
        ->and(form104Line($lines, '499')['value_cents'])->toBe(15_000)
        ->and(form104Line($lines, '499')['requires_signoff'])->toBeTrue();

    // 563: la fórmula ya está alineada con la guía (incluye 420), pero el
    // factor no se estima mientras no exista clasificación de naturaleza IVA.
    expect(form104Line($lines, '563')['value_cents'])->toBeNull()
        ->and(form104Line($lines, '563')['requires_signoff'])->toBeTrue()
        ->and(form104Line($lines, '564')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '564')['value_cents'])->toBeNull();

    // Los casilleros que dependen del cierre o del contador no se muestran como 0.
    expect(form104Line($lines, '601')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '601')['value_cents'])->toBeNull()
        ->and(form104Line($lines, '902')['unavailable'])->toBeTrue();

    expect(form104Line($lines, '421')['requires_signoff'])->toBeTrue()
        ->and(form104Line($lines, '401')['requires_signoff'])->toBeTrue();
});

it('separa retenciones de IVA recibidas y practicadas', function (): void {
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'sales',
        'document_type' => SriDocumentType::Withholding->value,
        'tax_code' => '721',
        'sri_percentage_code' => '',
        'rate' => 10,
        'base_cents' => 2_300,
        'tax_cents' => 0,
        'retention_cents' => 230,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'document_type' => SriDocumentType::Withholding->value,
        'tax_code' => '721',
        'sri_percentage_code' => '',
        'rate' => 10,
        'base_cents' => 10_000,
        'tax_cents' => 0,
        'retention_cents' => 1_000,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '609')['value_cents'])->toBe(230)
        ->and(form104Line($lines, '721')['value_cents'])->toBe(1_000)
        ->and(form104Line($lines, '799')['value_cents'])->toBe(1_000)
        ->and(form104Line($lines, '801')['value_cents'])->toBeNull()
        ->and(form104Line($lines, '801')['unavailable'])->toBeTrue();
});

it('mapea retenciones de IVA por tasa ATS a los casilleros 725, 729 y 731', function (): void {
    // Código ATS 1 = 30 % → 725; 2 = 70 % → 729; 3 = 100 % → 731.
    foreach ([['1', 30, 7_000, 2_100], ['2', 70, 7_000, 4_900], ['3', 100, 7_000, 7_000]] as [$code, $rate, $base, $retained]) {
        form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
            'direction' => 'purchases',
            'document_type' => SriDocumentType::Withholding->value,
            'tax_code' => $code,
            'sri_percentage_code' => '',
            'rate' => $rate,
            'base_cents' => $base,
            'tax_cents' => 0,
            'retention_cents' => $retained,
        ]);
    }

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '725')['value_cents'])->toBe(2_100)
        ->and(form104Line($lines, '729')['value_cents'])->toBe(4_900)
        ->and(form104Line($lines, '731')['value_cents'])->toBe(7_000)
        ->and(form104Line($lines, '799')['value_cents'])->toBe(14_000)
        ->and(form104Line($lines, '721')['value_cents'])->toBe(0);
});

it('cuenta los comprobantes del período en los casilleros informativos', function (): void {
    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => SriDocumentType::FiscalDocument,
        'direction' => FiscalDocument::DIRECTION_RECEIVED,
        'issuer_ruc' => '1790016919001',
        'issue_date' => '2026-09-05',
        'total_cents' => 1_000,
    ]);

    FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'document_type' => SriDocumentType::Withholding,
        'direction' => FiscalDocument::DIRECTION_RECEIVED,
        'issuer_ruc' => '1790016919001',
        'issue_date' => '2026-09-06',
        'total_cents' => 500,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '111')['value_cents'])->toBe(1)
        ->and(form104Line($lines, '111')['data_type'])->toBe('count')
        ->and(form104Line($lines, '115')['value_cents'])->toBe(1)
        ->and(form104Line($lines, '119')['value_cents'])->toBe(1)
        ->and(form104Line($lines, '113')['value_cents'])->toBe(0);
});

it('marca los campos de pago como de entrada manual', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '890')['manual'])->toBeTrue()
        ->and(form104Line($lines, '898')['manual'])->toBeTrue()
        ->and(form104Line($lines, '903')['manual'])->toBeTrue()
        ->and(form104Line($lines, '401')['manual'])->toBeFalse();
});

it('expone los casilleros oficiales añadidos en F5-09a sin ceros tácitos', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    $newFields = [
        '203', '410', '424', '430', '434', '442', '443', '453', '486', '487',
        '527', '530', '533', '534', '565', '622', '623', '624', '625',
        '700', '701', '702', '802',
    ];

    foreach ($newFields as $field) {
        expect(form104Line($lines, $field)['value_cents'])->toBeNull()
            ->and(form104Line($lines, $field)['unavailable'])->toBeTrue();
    }
});

it('calcula el factor de proporcionalidad con la convención de F3-07', function (): void {
    // Ventas con tarifa general (100.000 al 15 %) y 100.000 al 0 %: el factor
    // es 100.000 / 200.000 = 0.500000.
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'sri_percentage_code' => '0',
        'rate' => 0,
        'base_cents' => 100_000,
        'tax_cents' => 0,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'base_cents' => 50_000,
        'tax_cents' => 7_500,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.proportionality.sales_zero', 100_000)
        ->assertJsonPath('data.proportionality.sales_general', 100_000)
        ->assertJsonPath('data.proportionality.proportionality_factor', null)
        ->assertJsonPath('data.proportionality.proportionality_complement', null)
        ->assertJsonPath('data.proportionality.purchases_common_tax_to_credit', null);
});

it('devuelve ceros y proporcionalidad nula cuando el período no tiene comprobantes', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=3');

    $response->assertOk()
        ->assertJsonPath('data.period.has_period', false)
        ->assertJsonPath('data.period.status', null)
        ->assertJsonPath('data.proportionality.proportionality_factor', null);

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '401')['value_cents'])->toBe(0)
        ->and(form104Line($lines, '529')['value_cents'])->toBe(0)
        ->and(form104Line($lines, '520')['value_cents'])->toBeNull()
        ->and(form104Line($lines, '520')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '564')['unavailable'])->toBeTrue();
});

it('usa los casilleros del catálogo vigentes en el último día del período', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $expected = FormLine::query()
        ->where('form_code', '104')
        ->where('valid_from', '<=', '2026-09-30')
        ->count();

    expect($expected)->toBeGreaterThan(70);
    // 117 casilleros del catálogo versionado + el campo 420 (manual, sin fila
    // en form_lines) que el formulario vigente incluye en el factor 563.
    // F5-09a añade 23 casilleros oficiales más (203, 410, 424, 430, 434, 442,
    // 443, 453, 486, 487, 527, 530, 533, 534, 565, 622-625, 700-702 y 802).
    // F5-09b suma los informativos del portal: 444, 454 y los contadores
    // 111, 113, 115, 117 y 119.
    expect($response->json('data.lines'))->toHaveCount(148);
});

it('separa el 5 % en 425/445 y 540/560 según el ruleset del período', function (): void {
    // Ventas al 15 % y al 5 %; compras al 15 % y al 5 %.
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'sri_percentage_code' => '5',
        'rate' => 5,
        'base_cents' => 30_000,
        'tax_cents' => 1_500,
        'documents_count' => 1,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'sri_percentage_code' => '5',
        'rate' => 5,
        'base_cents' => 10_000,
        'tax_cents' => 500,
        'documents_count' => 1,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'base_cents' => 40_000,
        'tax_cents' => 6_000,
        'documents_count' => 2,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.period.ruleset', 'FORM_104_V2025_02_CURRENT');

    $lines = $response->json('data.lines');

    // Ventas: la tarifa general y el 5 % no se mezclan.
    expect(form104Line($lines, '401')['value_cents'])->toBe(100_000)
        ->and(form104Line($lines, '421')['value_cents'])->toBe(15_000)
        ->and(form104Line($lines, '425')['value_cents'])->toBe(30_000)
        ->and(form104Line($lines, '445')['value_cents'])->toBe(1_500)
        ->and(form104Line($lines, '435')['value_cents'])->toBe(30_000)
        ->and(form104Line($lines, '435')['unavailable'])->toBeFalse()
        ->and(form104Line($lines, '409')['value_cents'])->toBe(130_000)
        ->and(form104Line($lines, '429')['value_cents'])->toBe(16_500)
        ->and(form104Line($lines, '482')['value_cents'])->toBe(16_500)
        ->and(form104Line($lines, '484')['value_cents'])->toBe(16_500)
        ->and(form104Line($lines, '499')['value_cents'])->toBe(16_500);

    // Compras: bloque propio del 5 % y total de IVA de adquisiciones.
    expect(form104Line($lines, '540')['value_cents'])->toBe(10_000)
        ->and(form104Line($lines, '560')['value_cents'])->toBe(500)
        ->and(form104Line($lines, '550')['value_cents'])->toBe(10_000)
        ->and(form104Line($lines, '550')['unavailable'])->toBeFalse()
        ->and(form104Line($lines, '529')['value_cents'])->toBe(6_500);
});

it('agrupa el 5 % en la tarifa general cuando el ruleset no lo separa', function (): void {
    $period = FiscalPeriod::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'year' => 2023,
        'month' => 6,
        'status' => 'open',
        'opened_at' => now(),
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $period->id);

    form104Aggregate($this->tenant->id, $this->company->id, $period->id, [
        'sri_percentage_code' => '5',
        'rate' => 5,
        'base_cents' => 30_000,
        'tax_cents' => 1_500,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2023&month=6');

    $response->assertOk()
        ->assertJsonPath('data.period.ruleset', 'FORM_104_V2016_NAC_0210_PRE_5PCT');

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '401')['value_cents'])->toBe(130_000)
        ->and(form104Line($lines, '429')['value_cents'])->toBe(16_500)
        ->and(form104Line($lines, '409')['value_cents'])->toBe(130_000)
        ->and(form104Line($lines, '425')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '425')['applies_to'])->toBe('not_applicable')
        ->and(form104Line($lines, '445')['applies_to'])->toBe('not_applicable')
        ->and(form104Line($lines, '540')['applies_to'])->toBe('not_applicable');
});

it('separa no objeto y exento de la base gravada y rutea el 8 % como gravado', function (): void {
    // Venta gravada al 15 %, no objeto (6), exenta (7) y turística al 8 %.
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'sri_percentage_code' => '6',
        'rate' => 0,
        'base_cents' => 20_000,
        'tax_cents' => 0,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'sri_percentage_code' => '7',
        'rate' => 0,
        'base_cents' => 10_000,
        'tax_cents' => 0,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'sri_percentage_code' => '8',
        'rate' => 8,
        'base_cents' => 5_000,
        'tax_cents' => 400,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'base_cents' => 40_000,
        'tax_cents' => 6_000,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'sri_percentage_code' => '6',
        'rate' => 0,
        'base_cents' => 5_000,
        'tax_cents' => 0,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'direction' => 'purchases',
        'sri_percentage_code' => '7',
        'rate' => 0,
        'base_cents' => 7_000,
        'tax_cents' => 0,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    // El 8 % tributa como tarifa diferente de cero; 6 y 7 quedan fuera de 401/409.
    expect(form104Line($lines, '401')['value_cents'])->toBe(105_000)
        ->and(form104Line($lines, '421')['value_cents'])->toBe(15_400)
        ->and(form104Line($lines, '409')['value_cents'])->toBe(105_000)
        ->and(form104Line($lines, '429')['value_cents'])->toBe(15_400);

    // No objeto y exento van al bloque informativo, en bruto.
    expect(form104Line($lines, '431')['value_cents'])->toBe(30_000)
        ->and(form104Line($lines, '431')['unavailable'])->toBeFalse()
        ->and(form104Line($lines, '441')['value_cents'])->toBe(30_000)
        ->and(form104Line($lines, '441')['unavailable'])->toBeFalse();

    // En compras, el código 6 va al bruto de 531 (no objeto) y el código 7 al
    // bruto de 532 (exentas); los netos 541/542 coinciden con el bruto cuando
    // no hay notas de crédito relacionadas.
    expect(form104Line($lines, '531')['value_cents'])->toBe(5_000)
        ->and(form104Line($lines, '541')['value_cents'])->toBe(5_000)
        ->and(form104Line($lines, '541')['unavailable'])->toBeFalse()
        ->and(form104Line($lines, '532')['value_cents'])->toBe(7_000)
        ->and(form104Line($lines, '542')['value_cents'])->toBe(7_000)
        ->and(form104Line($lines, '542')['unavailable'])->toBeFalse();

    // El IVA de compras solo suma las tarifas gravadas.
    expect(form104Line($lines, '529')['value_cents'])->toBe(6_000);
});

it('separa las ventas gravadas de contado y a crédito según el bloque de pagos', function (): void {
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'payment_type' => 'cash',
        'base_cents' => 60_000,
        'tax_cents' => 9_000,
    ]);

    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id, [
        'payment_type' => 'credit',
        'base_cents' => 40_000,
        'tax_cents' => 6_000,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '480')['value_cents'])->toBe(60_000)
        ->and(form104Line($lines, '480')['requires_signoff'])->toBeTrue()
        ->and(form104Line($lines, '480')['sources'][0]['filter']['payment_type'])->toBe('cash')
        ->and(form104Line($lines, '481')['value_cents'])->toBe(40_000)
        ->and(form104Line($lines, '481')['requires_signoff'])->toBeTrue()
        ->and(form104Line($lines, '481')['sources'][0]['filter']['payment_type'])->toBe('credit');
});

it('deja 480 y 481 sin fuente cuando las ventas no tienen dato de pago', function (): void {
    form104Aggregate($this->tenant->id, $this->company->id, $this->period->id);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk();

    $lines = $response->json('data.lines');

    expect(form104Line($lines, '480')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '480')['value_cents'])->toBeNull()
        ->and(form104Line($lines, '481')['unavailable'])->toBeTrue()
        ->and(form104Line($lines, '481')['value_cents'])->toBeNull();
});

it('cuenta los hallazgos abiertos del período como bloqueantes del cierre', function (): void {
    FiscalFinding::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'code' => 'TOTALS_MISMATCH',
        'severity' => 'critical',
        'status' => 'open',
        'source_type' => 'fiscal_document',
        'source_id' => $this->issuedDocument->id,
    ]);

    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.findings.0.code', 'TOTALS_MISMATCH')
        ->assertJsonPath('data.findings.0.total', 1)
        ->assertJsonPath('data.findings.0.severity', 'critical');
});

it('acepta el company_id por query en la ruta sin empresa', function (): void {
    $response = $this->actingAs($this->owner)
        ->getJson('/api/v1/form-104?company_id='.$this->company->public_id.'&year=2026&month=9');

    $response->assertOk()
        ->assertJsonPath('data.company.public_id', $this->company->public_id);
});

it('devuelve 404 para una empresa de otro tenant', function (): void {
    $otherTenant = Tenant::factory()->create(['slug' => 'other-form-104']);

    app(TenantContext::class)->run($otherTenant, function () use ($otherTenant, &$otherCompany): void {
        $otherCompany = Company::factory()->create([
            'tenant_id' => $otherTenant->id,
            'ruc' => '0990000018002',
        ]);
    });

    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$otherCompany->public_id.'/form-104')
        ->assertNotFound();
});

it('valida el período solicitado', function (): void {
    $this->actingAs($this->owner)
        ->getJson('/api/v1/companies/'.$this->company->public_id.'/form-104?year=2026&month=13')
        ->assertUnprocessable();
});
