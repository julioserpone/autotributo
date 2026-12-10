<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ComputePeriodAggregates;
use App\Domain\Fiscal\Jobs\RecomputeSriRunAggregatesJob;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Models\TaxRate;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentPayment;
use App\Domain\FiscalDocuments\Models\FiscalDocumentTax;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Sri\ReconcileFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'aggregates-integration']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919001',
    ]);

    // Catálogo vigente para los códigos de porcentaje usados en la prueba.
    foreach ([
        ['2', 'IVA 12%', '2', 12],
        ['4', 'IVA 15%', '4', 15],
        ['0', 'IVA 0%', '0', 0],
    ] as [$label, $code, $pct, $rate]) {
        TaxRate::query()->create([
            'code' => 'IVA',
            'label' => $label,
            'sri_percentage_code' => $pct,
            'rate' => $rate,
            'valid_from' => '2024-01-01',
            'valid_to' => null,
            'legal_basis' => 'test',
            'source' => 'test',
        ]);
    }
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * Crea una factura recibida con un impuesto de cabecera.
 */
function aggDoc(
    string $issueDate,
    string $percentageCode,
    string $rate,
    int $base,
    int $tax,
    string $accessKey,
    string $documentType = '01',
    string $direction = 'received',
): FiscalDocument {
    $doc = FiscalDocument::factory()->create([
        'tenant_id' => test()->tenant->id,
        'company_id' => test()->company->id,
        'access_key' => $accessKey,
        'issue_date' => $issueDate,
        'document_type' => $documentType,
        'direction' => $direction,
        'subtotal_cents' => $base,
        'tax_cents' => $tax,
        'total_cents' => $base + $tax,
    ]);

    FiscalDocumentTax::create([
        'tenant_id' => test()->tenant->id,
        'fiscal_document_id' => $doc->id,
        'tax_code' => '2',
        'sri_percentage_code' => $percentageCode,
        'rate' => $rate,
        'base_cents' => $base,
        'amount_cents' => $tax,
    ]);

    return $doc;
}

it('agrega dos meses con tarifas mixtas, ventas y compras sin perder filas', function (): void {    // Octubre: compra 12% y 15%, venta 15%.
    aggDoc('2026-10-03', '2', '0', 10_000, 1_200, str_repeat('1', 49));
    aggDoc('2026-10-07', '4', '0', 20_000, 3_000, str_repeat('2', 49));
    aggDoc('2026-10-10', '4', '0', 5_000, 750, str_repeat('3', 49), '01', 'issued');

    // Noviembre: compra 0% y retención.
    aggDoc('2026-11-02', '0', '0', 8_000, 0, str_repeat('4', 49));

    $compute = app(ComputePeriodAggregates::class);

    $oct = $compute->handle($this->company, 2026, 10);
    $nov = $compute->handle($this->company, 2026, 11);

    expect($oct->aggregation_status)->toBe(FiscalPeriod::AGGREGATION_COMPLETED)
        ->and($nov->aggregation_status)->toBe(FiscalPeriod::AGGREGATION_COMPLETED);

    // Octubre: 3 buckets (compra 12%, compra 15%, venta 15%).
    expect(PeriodAggregate::query()->where('fiscal_period_id', $oct->id)->count())->toBe(3);

    $octPurchases12 = PeriodAggregate::query()
        ->where('fiscal_period_id', $oct->id)
        ->where('direction', 'purchases')
        ->where('sri_percentage_code', '2')
        ->firstOrFail();
    expect($octPurchases12->base_cents)->toBe(10_000)
        ->and($octPurchases12->tax_cents)->toBe(1_200)
        ->and((float) $octPurchases12->rate)->toBe(12.0);

    $octPurchases15 = PeriodAggregate::query()
        ->where('fiscal_period_id', $oct->id)
        ->where('direction', 'purchases')
        ->where('sri_percentage_code', '4')
        ->firstOrFail();
    expect($octPurchases15->base_cents)->toBe(20_000)
        ->and($octPurchases15->tax_cents)->toBe(3_000);

    $octSales15 = PeriodAggregate::query()
        ->where('fiscal_period_id', $oct->id)
        ->where('direction', 'sales')
        ->where('sri_percentage_code', '4')
        ->firstOrFail();
    expect($octSales15->base_cents)->toBe(5_000)
        ->and($octSales15->tax_cents)->toBe(750);

    // Noviembre: 1 bucket (compra 0%).
    expect(PeriodAggregate::query()->where('fiscal_period_id', $nov->id)->count())->toBe(1);
    $novRow = PeriodAggregate::query()->where('fiscal_period_id', $nov->id)->firstOrFail();
    expect($novRow->base_cents)->toBe(8_000)
        ->and($novRow->tax_cents)->toBe(0)
        ->and((float) $novRow->rate)->toBe(0.0);
});

it('incluye notas de crédito y débito como documentos con su dirección', function (): void {
    aggDoc('2026-10-12', '4', '0', 3_000, 450, str_repeat('5', 49), '04', 'received');
    aggDoc('2026-10-13', '4', '0', 1_000, 150, str_repeat('6', 49), '05', 'issued');

    $period = app(ComputePeriodAggregates::class)->handle($this->company, 2026, 10);

    $rows = PeriodAggregate::query()->where('fiscal_period_id', $period->id)->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('document_type')->sort()->values()->all())
        ->toBe(['04', '05'])
        ->and($rows->firstWhere('document_type', '04')->direction)->toBe('purchases')
        ->and($rows->firstWhere('document_type', '05')->direction)->toBe('sales');
});

it('acumula retenciones practicadas en un comprobante de retención', function (): void {
    $doc = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'access_key' => str_repeat('7', 49),
        'issue_date' => '2026-10-15',
        'document_type' => '07',
        'direction' => 'issued',
        'subtotal_cents' => 0,
        'tax_cents' => 0,
        'total_cents' => 0,
    ]);

    RetentionLine::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $doc->id,
        'tax_type' => 'renta',
        'retention_code' => '312',
        'base_cents' => 5_000,
        'amount_cents' => 50,
        'rate' => 1,
    ]);

    $period = app(ComputePeriodAggregates::class)->handle($this->company, 2026, 10);

    $row = PeriodAggregate::query()->where('fiscal_period_id', $period->id)->firstOrFail();

    expect($row->direction)->toBe('purchases')
        ->and($row->document_type)->toBe('07')
        ->and($row->tax_code)->toBe('312')
        ->and($row->base_cents)->toBe(5_000)
        ->and($row->retention_cents)->toBe(50)
        ->and($row->tax_cents)->toBe(0);
});

it('es idempotente: re-ejecutar no duplica filas y suma intentos', function (): void {
    aggDoc('2026-10-03', '4', '0', 10_000, 1_500, str_repeat('8', 49));

    $compute = app(ComputePeriodAggregates::class);

    $first = $compute->handle($this->company, 2026, 10);
    $rowsBefore = PeriodAggregate::query()->where('fiscal_period_id', $first->id)->count();

    $second = $compute->handle($this->company, 2026, 10);

    expect($second->id)->toBe($first->id)
        ->and($second->aggregation_attempts)->toBe(2)
        ->and(PeriodAggregate::query()->where('fiscal_period_id', $first->id)->count())->toBe($rowsBefore)
        ->and(PeriodAggregate::query()->where('fiscal_period_id', $first->id)->first()->base_cents)->toBe(10_000);
});

it('completa el período aunque haya un código de porcentaje desconocido', function (): void {
    aggDoc('2026-10-03', '99', '0', 1_000, 0, str_repeat('9', 49));

    $period = app(ComputePeriodAggregates::class)->handle($this->company, 2026, 10);

    expect($period->aggregation_status)->toBe(FiscalPeriod::AGGREGATION_COMPLETED)
        ->and(PeriodAggregate::query()->where('fiscal_period_id', $period->id)->count())->toBe(1);
});

it('el comando recalcula todos los meses con comprobantes y devuelve éxito', function (): void {
    aggDoc('2026-10-03', '4', '0', 10_000, 1_500, str_repeat('a', 49));
    aggDoc('2026-11-03', '2', '0', 5_000, 600, str_repeat('b', 49));

    $this->artisan('fiscal:compute-aggregates', [
        '--company' => $this->company->public_id,
    ])->assertExitCode(0);

    $months = FiscalPeriod::query()
        ->where('company_id', $this->company->id)
        ->orderBy('month')
        ->pluck('aggregation_status')
        ->all();

    expect($months)->toBe([
        FiscalPeriod::AGGREGATION_COMPLETED,
        FiscalPeriod::AGGREGATION_COMPLETED,
    ]);

    expect(PeriodAggregate::query()->count())->toBe(2);
});

it('el comando devuelve fallo con un período inválido', function (): void {
    aggDoc('2026-10-03', '4', '0', 10_000, 1_500, str_repeat('c', 49));

    $this->artisan('fiscal:compute-aggregates', [
        '--company' => $this->company->public_id,
        '--period' => '2026-13',
    ])->assertExitCode(1);
});

it('el job recalcula cada mes del run en el contexto de tenant', function (): void {
    aggDoc('2026-10-03', '4', '0', 10_000, 1_500, str_repeat('d', 49));
    aggDoc('2026-11-03', '2', '0', 5_000, 600, str_repeat('e', 49));

    $run = ReconcileFixtures::run($this->company, ['2026-10', '2026-11']);

    RecomputeSriRunAggregatesJob::forRun($run)->handle();

    $statuses = FiscalPeriod::query()
        ->where('company_id', $this->company->id)
        ->orderBy('month')
        ->pluck('aggregation_status')
        ->all();

    expect($statuses)->toBe([
        FiscalPeriod::AGGREGATION_COMPLETED,
        FiscalPeriod::AGGREGATION_COMPLETED,
    ]);
});

it('el job declara reintentos y timeout para la cola', function (): void {
    $job = RecomputeSriRunAggregatesJob::forRun(
        ReconcileFixtures::run($this->company, ['2026-10']),
    );

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->tries)->toBe(3)
        ->and($job->timeout)->toBe(120);
});

it('ComputePeriodAggregates lanza ante un tenant inexistente (el job puede reintentar)', function (): void {
    $company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '1790016919003',
    ]);

    DB::statement('SET session_replication_role = replica');

    DB::table('companies')
        ->where('id', $company->id)
        ->update(['tenant_id' => 999999]);

    DB::statement('SET session_replication_role = origin');

    $company->refresh();

    expect(fn () => app(ComputePeriodAggregates::class)->handle($company, 2026, 10))
        ->toThrow(ModelNotFoundException::class);
});

it('separa las ventas gravadas por forma de pago en los agregados', function (): void {
    $cash = aggDoc('2026-10-10', '4', '15', 10_000, 1_500, str_repeat('5', 49), '01', 'issued');
    FiscalDocumentPayment::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $cash->id,
        'payment_method' => '01',
        'total_cents' => 11_500,
        'term_days' => 0,
    ]);

    $credit = aggDoc('2026-10-11', '4', '15', 5_000, 750, str_repeat('6', 49), '01', 'issued');
    FiscalDocumentPayment::create([
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $credit->id,
        'payment_method' => '19',
        'total_cents' => 5_750,
        'term_days' => 30,
    ]);

    // Sin bloque <pagos>: no se asume contado.
    aggDoc('2026-10-12', '4', '15', 2_000, 300, str_repeat('7', 49), '01', 'issued');

    $period = app(ComputePeriodAggregates::class)->handle($this->company, 2026, 10);

    $rows = PeriodAggregate::query()
        ->where('fiscal_period_id', $period->id)
        ->where('direction', 'sales')
        ->get()
        ->keyBy('payment_type');

    expect($rows)->toHaveCount(3)
        ->and($rows['cash']->base_cents)->toBe(10_000)
        ->and($rows['cash']->tax_cents)->toBe(1_500)
        ->and($rows['credit']->base_cents)->toBe(5_000)
        ->and($rows['credit']->tax_cents)->toBe(750)
        ->and($rows['unspecified']->base_cents)->toBe(2_000);
});

it('marca como mixed una factura pagada en parte al contado y en parte a crédito', function (): void {
    $document = aggDoc('2026-10-10', '4', '15', 10_000, 1_500, str_repeat('8', 49), '01', 'issued');

    foreach ([['01', 0], ['19', 30]] as [$method, $term]) {
        FiscalDocumentPayment::create([
            'tenant_id' => $this->tenant->id,
            'fiscal_document_id' => $document->id,
            'payment_method' => $method,
            'total_cents' => 5_750,
            'term_days' => $term,
        ]);
    }

    $period = app(ComputePeriodAggregates::class)->handle($this->company, 2026, 10);

    $row = PeriodAggregate::query()
        ->where('fiscal_period_id', $period->id)
        ->where('direction', 'sales')
        ->firstOrFail();

    expect($row->payment_type)->toBe('mixed')
        ->and($row->base_cents)->toBe(10_000);
});
