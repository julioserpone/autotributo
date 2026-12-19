<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Data;

/**
 * Borrador estructural del Formulario 104 (F4-09).
 *
 * El borrador es **de solo lectura derivada**: no persiste nada, no reemplaza
 * a la declaración real de F5-02 ni cierra el período. Sirve para ver, con los
 * comprobantes ya importados, qué cifras alimentaría cada casillero y desde
 * dónde sale.
 *
 * Los casilleros marcados como `requires_signoff` dependen de la convención
 * que firme el contador (`docs/fiscal-signoff.md`); el cálculo existe y es
 * reproducible, pero no se presenta como definitivo. Los que tienen
 * `unavailable` no se calculan todavía porque la fuente de datos no está en
 * `period_aggregates` (créditos de períodos anteriores o no clasificados).
 *
 * @see docs/02-implementation-plan.md § F4-09
 * @see docs/fiscal-signoff.md
 */
final readonly class Form104Draft
{
    public const STATUS_DRAFT = 'draft';

    public const FORM_CODE = '104';

    /**
     * @param  array{public_id: string, legal_name: string, ruc: string}  $company
     * @param  array{
     *     form_code: string,
     *     resolution: string,
     *     year: int,
     *     month: int,
     *     period_kind: string,
     *     period_label: string,
     *     period_number: int,
     *     from: string,
     *     to: string,
     *     ruleset: string,
     *     ruleset_label: string,
     *     status: string|null,
     *     locked_at: string|null,
     *     computed_at: string|null,
     *     has_period: bool,
     *     aggregation_status: string,
     *     aggregation_error: string|null,
     *     aggregated_at: string|null,
     * }  $period
     * @param  array{
     *     draft: bool,
     *     editable: bool,
     *     source: string,
     *     requires_signoff: bool,
     *     overrides_count: int,
     *     notice: string,
     * }  $status
     * @param  list<array<string, mixed>>  $lines
     * @param  array{
     *     sales_zero: int,
     *     sales_general: int,
     *     proportionality_factor: string|null,
     *     proportionality_complement: string|null,
     *     purchases_common_tax_to_credit: int|null,
     * }  $proportionality
     * @param  list<array{year: int, month: int, status: string|null, complete: bool}>  $previous_periods
     * @param  list<array{code: string, label: string, severity: string, total: int}>  $findings
     * @param  array<string, mixed>  $profile
     * @param  array{status: string, declaration_id: int|null, period_label: string|null, fields: array<int|string, array<string, mixed>>}  $carry_forward
     * @param  list<array{code: string, field: string, message: string, severity: string}>  $validation_findings
     * @param  array<string, mixed>  $iva_nature
     * @param  array{
     *     form_code: string,
     *     resolution: string,
     *     groups: list<array<string, mixed>>,
     *     layout: list<array<string, mixed>>,
     *     sections: list<array{key: string, title: string}>,
     * }  $official_form
     */
    public function __construct(
        public array $company,
        public array $period,
        public array $status,
        public array $lines,
        public array $proportionality,
        public array $previous_periods,
        public array $findings,
        public array $profile,
        public array $carry_forward,
        public array $validation_findings,
        public array $iva_nature,
        public array $official_form,
    ) {}

    /**
     * Representación serializable del borrador, usada por la API y como foto
     * persistida de la declaración (F5-02).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'company' => $this->company,
            'period' => $this->period,
            'status' => $this->status,
            'lines' => $this->lines,
            'proportionality' => $this->proportionality,
            'previous_periods' => $this->previous_periods,
            'findings' => $this->findings,
            'profile' => $this->profile,
            'carry_forward' => $this->carry_forward,
            'iva_nature' => $this->iva_nature,
            'validation_findings' => $this->validation_findings,
            'official_form' => $this->official_form,
        ];
    }
}
