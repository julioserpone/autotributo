<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Crea una tabla nueva copiando los conceptos de otra, para que la contadora
 * pueda preparar un mes que el SRI aún no publica y activarlo manualmente.
 */
final readonly class CopyRetentionTable
{
    public function __construct(private CreateRetentionTable $create) {}

    public function handle(
        RetentionRateTable $source,
        CarbonImmutable $effectiveFrom,
        ?string $name = null,
        ?User $user = null,
    ): RetentionRateTable {
        /** @var list<RetentionTableRow> $rows */
        $rows = $source->rates->map(
            fn ($rate): RetentionTableRow => new RetentionTableRow(
                code: $rate->code,
                label: $rate->label,
                form103Field: $rate->form_103_field,
                rate: $rate->rate === null ? null : (string) $rate->rate,
                kind: $rate->rate_kind,
                rateExpression: $rate->rate_expression,
                changedInPublication: false,
                legalBasis: $rate->legal_basis,
                options: array_values($rate->options->map(
                    fn ($option): array => [
                        'rate' => $option->rate === null ? null : (string) $option->rate,
                        'condition_key' => $option->condition_key,
                        'condition_label' => $option->condition_label,
                        'legal_basis' => $option->legal_basis,
                    ],
                )->all()),
            ),
        )->values()->all();

        return $this->create->handle(
            taxType: $source->tax_type,
            effectiveFrom: $effectiveFrom,
            name: $name ?? sprintf(
                'Retenciones %s — %s %d',
                $source->tax_type->value,
                $this->spanishMonth($effectiveFrom->month),
                $effectiveFrom->year,
            ),
            rows: $rows,
            sourceFileName: null,
            sourceChecksum: null,
            user: $user,
            notes: sprintf('Copiada de «%s».', $source->name),
            status: RetentionTableStatus::Draft,
        );
    }

    private function spanishMonth(int $month): string
    {
        return ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'][$month - 1] ?? (string) $month;
    }
}
