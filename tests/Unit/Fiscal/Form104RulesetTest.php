<?php

declare(strict_types=1);

use App\Domain\Fiscal\Catalogs\Form104Ruleset;

it('resuelve el ruleset por la fecha del período fiscal', function (int $year, int $month, Form104Ruleset $expected): void {
    expect(Form104Ruleset::forPeriod($year, $month))->toBe($expected);
})->with([
    'antes del 5 % de ventas' => [2024, 3, Form104Ruleset::V2016_NAC_0210_PRE_5PCT],
    'abril 2024 abre el 5 % de ventas' => [2024, 4, Form104Ruleset::V2024_04_TO_2025_01],
    'enero 2025 aún sin compras al 5 %' => [2025, 1, Form104Ruleset::V2024_04_TO_2025_01],
    'febrero 2025 abre el 5 % de compras' => [2025, 2, Form104Ruleset::V2025_02_CURRENT],
    'período reciente' => [2026, 9, Form104Ruleset::V2025_02_CURRENT],
    'junio 2016 estrena la resolución' => [2016, 6, Form104Ruleset::V2016_NAC_0210_PRE_5PCT],
    'mayo 2016 queda legado' => [2016, 5, Form104Ruleset::LEGACY_PRE_2016],
]);

it('declara qué bloques del 5 % tiene cada ruleset', function (): void {
    expect(Form104Ruleset::V2025_02_CURRENT->hasFivePercentSales())->toBeTrue()
        ->and(Form104Ruleset::V2025_02_CURRENT->hasFivePercentPurchases())->toBeTrue()
        ->and(Form104Ruleset::V2024_04_TO_2025_01->hasFivePercentSales())->toBeTrue()
        ->and(Form104Ruleset::V2024_04_TO_2025_01->hasFivePercentPurchases())->toBeFalse()
        ->and(Form104Ruleset::V2016_NAC_0210_PRE_5PCT->hasFivePercentSales())->toBeFalse()
        ->and(Form104Ruleset::V2016_NAC_0210_PRE_5PCT->hasFivePercentPurchases())->toBeFalse();
});

it('marca el período anterior a 2016 como sin mapa', function (): void {
    expect(Form104Ruleset::LEGACY_PRE_2016->isMapped())->toBeFalse()
        ->and(Form104Ruleset::V2016_NAC_0210_PRE_5PCT->isMapped())->toBeTrue();
});
