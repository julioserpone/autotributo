<?php

declare(strict_types=1);

use App\Domain\Fiscal\Actions\ValidateFiscalCatalogs;
use App\Domain\Fiscal\Enums\RetentionRateKind;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Fiscal\Models\TaxRate;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function catalogTaxRate(string $code, string $from, string $percentage = '4', ?string $to = null): TaxRate
{
    return TaxRate::query()->create([
        'code' => 'IVA',
        'sri_percentage_code' => $percentage,
        'rate' => '15',
        'label' => 'IVA '.$code,
        'valid_from' => $from,
        'valid_to' => $to,
        'source' => 'test',
    ]);
}

function catalogRetentionRate(string $code, string $from, int $tableId, ?string $to = null): RetentionRate
{
    return RetentionRate::query()->create([
        'retention_rate_table_id' => $tableId,
        'tax_type' => RetentionTaxType::IncomeTax,
        'code' => $code,
        'rate' => '2',
        'rate_kind' => RetentionRateKind::Fixed,
        'label' => 'Retención '.$code,
        'valid_from' => $from,
        'valid_to' => $to,
        'source' => 'test',
    ]);
}

function catalogRetentionTable(): RetentionRateTable
{
    return RetentionRateTable::query()->create([
        'tax_type' => RetentionTaxType::IncomeTax,
        'name' => 'Tabla de control',
        'effective_from' => '2026-01-01',
        'status' => 'active',
    ]);
}

it('devuelve una lista vacía con catálogos sin filas', function (): void {
    expect(app(ValidateFiscalCatalogs::class)->handle())->toBe([]);
});

it('reporta una vigencia que termina antes de empezar', function (): void {
    catalogTaxRate('roto', '2026-05-01', '4', '2026-04-01');

    $issues = app(ValidateFiscalCatalogs::class)->handle();

    expect($issues)->toHaveCount(1)
        ->and($issues[0])->toContain('valid_to anterior a valid_from');
});

it('reporta el solapamiento cuando la versión anterior no tiene valid_to', function (): void {
    $table = catalogRetentionTable();
    catalogRetentionRate('303', '2026-01-01', $table->id);
    catalogRetentionRate('303', '2026-02-01', $table->id);

    $issues = app(ValidateFiscalCatalogs::class)->handle();

    expect($issues)->toContain('retention_rates [IR|303|'.$table->id.']: la versión anterior no tiene valid_to y se solapa con 2026-02-01.');
});

it('reporta el hueco entre dos vigencias consecutivas', function (): void {
    $table = catalogRetentionTable();
    catalogRetentionRate('303', '2024-01-01', $table->id, '2024-01-31');
    catalogRetentionRate('303', '2024-03-01', $table->id);

    $issues = app(ValidateFiscalCatalogs::class)->handle();

    expect($issues)->toContain('retention_rates [IR|303|'.$table->id.']: hueco entre 2024-01-31 y 2024-03-01.');
});

it('reporta el solapamiento entre dos vigencias cerradas', function (): void {
    $table = catalogRetentionTable();
    catalogRetentionRate('304', '2026-01-01', $table->id, '2026-03-31');
    catalogRetentionRate('304', '2026-02-01', $table->id);

    $issues = app(ValidateFiscalCatalogs::class)->handle();

    expect($issues)->toContain('retention_rates [IR|304|'.$table->id.']: solapamiento entre 2026-03-31 y 2026-02-01.');
});
