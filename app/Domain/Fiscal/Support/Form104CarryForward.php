<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Support;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\CarryForwardData;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;

/**
 * Arrastre de saldos entre declaraciones 104 (F5-09f).
 *
 * El formulario del SRI copia los saldos de la última declaración **cerrada**
 * (aprobada o presentada) del período anterior del mismo contribuyente y de la
 * misma periodicidad. Son cifras de solo lectura en el período actual:
 *
 * | Destino | Origen (declaración anterior) |
 * |---|---|
 * | 483 | 485 (impuesto a liquidar en el próximo mes) |
 * | 605 | 615 (crédito por adquisiciones e importaciones) |
 * | 606 | 617 (crédito por retenciones en la fuente) |
 * | 607 | 618 (compensación con medio electrónico) |
 * | 608 | 619 (compensación de zonas afectadas) |
 *
 * Las declaraciones `draft`, `in_review` o `superseded` no son fuente. Si no
 * existe una declaración cerrada anterior, o el casillero de origen no tiene
 * valor conocido, el estado queda `pending` y el borrador no presenta la cifra
 * como cero: el contador puede confirmarla por override (que la deja
 * `confirmed_zero` si confirma un cero).
 */
final readonly class Form104CarryForward
{
    /**
     * Casillero destino → casillero origen en la declaración anterior.
     *
     * Es una lista de pares y no un mapa con claves `'483'` porque PHP
     * convierte las claves numéricas en enteros y se pierde el tipo string.
     *
     * @var list<array{field: string, source: string}>
     */
    private const SOURCES = [
        ['field' => '483', 'source' => '485'],
        ['field' => '605', 'source' => '615'],
        ['field' => '606', 'source' => '617'],
        ['field' => '607', 'source' => '618'],
        ['field' => '608', 'source' => '619'],
    ];

    /** @return list<string> */
    public static function fields(): array
    {
        return array_map(
            static fn (array $pair): string => $pair['field'],
            self::SOURCES,
        );
    }

    public static function sourceFor(string $field): ?string
    {
        foreach (self::SOURCES as $pair) {
            if ($pair['field'] === $field) {
                return $pair['source'];
            }
        }

        return null;
    }

    /**
     * @return array<int|string, CarryForwardData>
     */
    public function resolve(
        Company $company,
        int $year,
        int $month,
        PeriodKind $kind,
    ): array {
        $previous = $this->previousDeclaration($company, $year, $month, $kind);

        if (! $previous instanceof TaxDeclaration) {
            return $this->pending(null);
        }

        $previousPayload = $previous->payload;

        if (! is_array($previousPayload) || ! is_array($previousPayload['lines'] ?? null)) {
            return $this->pending(null);
        }

        /** @var list<mixed> $previousLines */
        $previousLines = $previousPayload['lines'];
        $previousLabel = $previous->periodLabel();

        $valueOf = static function (string $field) use ($previousLines): array {
            foreach ($previousLines as $line) {
                if (! is_array($line) || (string) ($line['field'] ?? '') !== $field) {
                    continue;
                }

                $value = $line['value_cents'] ?? null;
                $overridden = ($line['overridden'] ?? false) === true;

                return [
                    'known' => is_int($value) && (! ($line['unavailable'] ?? false) || $overridden),
                    'value' => is_int($value) ? $value : 0,
                ];
            }

            return ['known' => false, 'value' => 0];
        };

        /** @var array<int|string, CarryForwardData> $result */
        $result = [];

        foreach (self::SOURCES as $pair) {
            $entry = $valueOf($pair['source']);

            $result[(string) $pair['field']] = $entry['known']
                ? new CarryForwardData(
                    CarryForwardData::STATUS_COMPLETED,
                    $previous->id,
                    $previousLabel,
                    ['field' => $pair['source'], 'value_cents' => $entry['value']],
                    $entry['value'],
                )
                : new CarryForwardData(
                    CarryForwardData::STATUS_PENDING,
                    $previous->id,
                    $previousLabel,
                    null,
                    0,
                );
        }

        return $result;
    }

    /**
     * Última declaración **cerrada** del período anterior con la misma
     * periodicidad. Para un período mensual es el mes anterior; para uno
     * semestral, el semestre anterior; para uno anual, el año anterior.
     */
    private function previousDeclaration(
        Company $company,
        int $year,
        int $month,
        PeriodKind $kind,
    ): ?TaxDeclaration {
        if ($year < 2000) {
            return null;
        }

        return TaxDeclaration::query()
            ->where('company_id', $company->id)
            ->where('form_code', '104')
            ->where('period_kind', $kind->value)
            ->whereIn('status', [DeclarationStatus::Approved->value, DeclarationStatus::Filed->value])
            ->where(static function ($query) use ($year, $month): void {
                $query->where('year', '<', $year)
                    ->orWhere(static function ($nested) use ($year, $month): void {
                        $nested->where('year', $year)->where('month', '<', $month);
                    });
            })
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->orderByDesc('version')
            ->first();
    }

    /**
     * @return array<int|string, CarryForwardData>
     */
    private function pending(?int $previousId): array
    {
        /** @var array<int|string, CarryForwardData> $result */
        $result = [];

        foreach (self::SOURCES as $pair) {
            $result[$pair['field']] = new CarryForwardData(
                CarryForwardData::STATUS_PENDING,
                $previousId,
                null,
                null,
                0,
            );
        }

        return $result;
    }
}
