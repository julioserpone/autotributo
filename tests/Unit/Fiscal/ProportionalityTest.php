<?php

declare(strict_types=1);

use App\Domain\Fiscal\Services\Proportionality;
use App\Domain\Shared\Values\Money;
use Brick\Math\BigDecimal;

it('calcula la porción de ventas con derecho a crédito con 6 decimales', function (
    int $salesWithCreditCents,
    int $totalSalesCents,
    ?string $expected,
): void {
    $ratio = Proportionality::creditRatio(
        Money::cents($salesWithCreditCents),
        Money::cents($totalSalesCents),
    );

    if ($expected === null) {
        expect($ratio)->toBeNull();

        return;
    }

    expect($ratio?->toScale(Proportionality::SCALE)->__toString())->toBe($expected)
        ->and($ratio?->getScale())->toBe(Proportionality::SCALE);
})->with([
    'solo ventas gravadas (todo con derecho)' => [100_00, 100_00, '1.000000'],
    'solo ventas 0 % con derecho' => [100_00, 100_00, '1.000000'],
    'solo ventas 0 % sin derecho' => [0, 100_00, '0.000000'],
    'caso base 25 %' => [100_00, 400_00, '0.250000'],
    'mitad y mitad' => [50_00, 100_00, '0.500000'],
    'sin ventas en el período' => [0, 0, null],
    'diez por ciento' => [100_00, 1_000_00, '0.100000'],
    'un tercio redondea a la baja' => [1, 3, '0.333333'],
    'dos tercios redondean al alza' => [2, 3, '0.666667'],
    'séptimo decimal cinco redondea al alza' => [1, 128, '0.007813'],
    'casi todo con derecho' => [999_999_00, 1_000_000_00, '0.999999'],
    'proporción mínima representable' => [1, 1_999_999, '0.000001'],
]);

it('rechaza ventas con derecho superiores al total', function (): void {
    Proportionality::creditRatio(Money::cents(101), Money::cents(100));
})->throws(InvalidArgumentException::class);

it('rechaza ventas negativas', function (): void {
    Proportionality::creditRatio(Money::cents(-1), Money::cents(100));
})->throws(InvalidArgumentException::class, 'no pueden ser negativas');

it('aplica el factor a un importe con redondeo HALF_UP a centavos', function (): void {
    $credit = Money::cents(10_000);

    expect(Proportionality::apply($credit, BigDecimal::of('0.250000'))->toCents())->toBe(2_500)
        ->and(Proportionality::apply(Money::cents(1_000), BigDecimal::of('0.333333'))->toCents())->toBe(333)
        ->and(Proportionality::apply(Money::cents(1_000), BigDecimal::of('0.666667'))->toCents())->toBe(667)
        ->and(Proportionality::apply($credit, BigDecimal::zero())->isZero())->toBeTrue();
});
