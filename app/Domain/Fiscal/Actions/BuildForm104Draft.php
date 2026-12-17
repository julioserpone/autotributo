<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Catalogs\Form104OfficialForm;
use App\Domain\Fiscal\Catalogs\Form104Ruleset;
use App\Domain\Fiscal\Data\CarryForwardData;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\FiscalRiskCode;
use App\Domain\Fiscal\Enums\FiscalRiskStatus;
use App\Domain\Fiscal\Enums\IvaQuestion;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\FiscalFinding;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\Form104LineOverride;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Support\Form104CarryForward;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\Sri\Enums\SriDocumentType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Construye el borrador del Formulario 104 con la estructura oficial (F4-09).
 *
 * El formulario se recorre **campo por campo** en el orden del XLS oficial
 * (`Form104OfficialForm`), no según los casilleros que hayan en el catálogo:
 * así una cifra del SRI nunca queda fuera de la vista por faltar en la tabla.
 *
 * Solo lectura: se recalcula desde `period_aggregates` y `form_lines` vigentes
 * al último día del período, sin escribir nada. Cada casillero declara de qué
 * agregados sale (`sources`) para hacer drill-down a la bandeja, si depende de
 * la firma del contador (`requires_signoff`) o si aún no tiene fuente
 * (`unavailable`). Un casillero sin fuente no se muestra como cero: un cero
 * silencioso en una declaración es una cifra falsa.
 *
 * El cierre del período, el arrastre de crédito y la declaración versionada
 * son de F5-02/F5-05; aquí no se crean ni modifican filas.
 */
final readonly class BuildForm104Draft
{
    private const IVA_TAX_CODE = '2';

    /** Códigos de porcentaje del SRI que corresponden a tarifa 0 %. */
    private const ZERO_PERCENTAGE_CODES = ['0'];

    /** Código de porcentaje del SRI para operaciones no objeto de IVA. */
    private const NOT_OBJECT_PERCENTAGE_CODE = '6';

    /** Código de porcentaje del SRI para operaciones exentas de IVA. */
    private const EXEMPT_PERCENTAGE_CODE = '7';

    private const PERCENTAGE_FIVE = '5';

    /**
     * Explicación permanente del casillero 563. El factor no se estima en el
     * borrador: sin la clasificación de naturaleza IVA de las ventas (403-406,
     * exportaciones y tarifa variable 420) cualquier cifra podría ser 1,000000
     * por omisión y sobreestimar el crédito del 564.
     */
    private const NOTE_563 = 'Factor 563 = (411 + 412 + 415 + 416 + 417 + 418 + 420) / 419, redondeado a 6 decimales HALF_UP. No se estima en el borrador: requiere clasificar toda la venta (0 % con y sin derecho, exportaciones, tarifa 5 % y campo 420) y conciliar con la base del 419.';

    public function __construct(
        private ResolveIvaDeclarationProfile $profile,
        private Form104CarryForward $carryForward,
    ) {}

    /**
     * Construye el borrador del período.
     *
     * `$kind` define el rango de fechas: mensual, semestral (enero-junio o
     * julio-diciembre) o anual. `month` se normaliza al primer mes del
     * período para que la misma combinación no cree dos borradores distintos.
     */
    public function handle(
        Company $company,
        int $year,
        int $month,
        PeriodKind|string|null $kind = PeriodKind::Monthly,
    ): Form104Draft {
        $kind = $kind instanceof PeriodKind
            ? $kind
            : PeriodKind::fromValue($kind);
        $month = $kind->startMonth($month);

        $start = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $end = Carbon::createFromDate($year, $kind->endMonth($month), 1)->endOfMonth();
        $ruleset = Form104Ruleset::forPeriod($year, $month);

        $period = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
            ->first();

        $profile = $this->profile->handle($company, $year, $month, $kind);
        $visibility = ResolveIvaDeclarationProfile::visibilityFor($profile['answers']);

        $aggregates = $this->aggregates($period);
        $periodFilter = [
            'date_from' => $start->toDateString(),
            'date_to' => $end->toDateString(),
        ];

        $carryForward = $this->carryForward->resolve($company, $year, $month, $kind);
        $values = $this->values($company, $aggregates, $ruleset, $start, $end, $carryForward);

        $catalog = FormLine::query()
            ->validOn($end->toDateString())
            ->where('form_code', Form104Draft::FORM_CODE)
            ->get()
            ->keyBy('line_code');

        /** @var Collection<string, FormLine> $catalog */

        /** @var Collection<string, Form104LineOverride> $overrides */
        $overrides = Form104LineOverride::query()
            ->where('company_id', $company->id)
            ->where('form_code', Form104Draft::FORM_CODE)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
            ->get()
            ->keyBy('line_code');

        /** @var list<array<string, mixed>> $lines */
        $lines = [];

        foreach (Form104OfficialForm::groups() as $group) {
            foreach ($group['blocks'] as $block) {
                foreach ($block['fields'] as $field) {
                    // La visibilidad del grupo (acordeón) manda sobre la del
                    // campo: «Retenciones» solo se muestra si el perfil lo
                    // confirma, aunque sus casilleros no declaren condición.
                    // Los casilleros de declaración sustitutiva (890, 897…999)
                    // solo aparecen cuando el perfil así lo indica.
                    $fieldTag = $field['visibility'];
                    $visible = ($group['visibility'] === null
                            || ($visibility[$group['visibility']] ?? false))
                        && ($fieldTag === null
                            || ($visibility[$fieldTag] ?? false));

                    $line = $this->line(
                        $field['section'],
                        $field,
                        $catalog,
                        $values,
                        $periodFilter,
                        $ruleset,
                        $group['key'],
                        $block['key'],
                        $visible,
                    );
                    $override = $overrides->get($field['field']);

                    $lines[] = $override instanceof Form104LineOverride
                        ? $this->applyOverride($line, $override)
                        : $line;
                }
            }
        }

        $editable = $period instanceof FiscalPeriod
            && $period->locked_at === null
            && ! in_array((string) $period->status, ['locked', 'closed'], true);

        $lines = $this->withValidationFindings($lines, $profile);

        return new Form104Draft(
            company: [
                'public_id' => $company->public_id,
                'legal_name' => $company->legal_name,
                'ruc' => $company->ruc,
            ],
            period: [
                'form_code' => Form104Draft::FORM_CODE,
                'resolution' => Form104OfficialForm::RESOLUTION,
                'year' => $year,
                'month' => $month,
                'period_kind' => $kind->value,
                'period_label' => $kind->labelFor($year, $month),
                'period_number' => $kind->periodNumber($month),
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
                // El formulario cambia por período: el motor resuelve el
                // ruleset antes de calcular y lo expone para auditoría.
                'ruleset' => $ruleset->value,
                'ruleset_label' => $ruleset->label(),
                'status' => $period?->status,
                'locked_at' => $period?->locked_at?->toIso8601String(),
                'computed_at' => $period?->aggregates()->max('computed_at'),
                'has_period' => $period instanceof FiscalPeriod,
                // F5-07a: un período sin agregados no es lo mismo que un fallo
                // de agregación; la UI debe poder decirlo.
                'aggregation_status' => $period instanceof FiscalPeriod
                    ? (string) $period->aggregation_status
                    : FiscalPeriod::AGGREGATION_PENDING,
                'aggregation_error' => $period instanceof FiscalPeriod
                    ? $period->aggregation_error
                    : null,
                'aggregated_at' => $period?->aggregated_at?->toIso8601String(),
            ],
            status: [
                'draft' => true,
                'editable' => $editable,
                'source' => 'period_aggregates',
                'requires_signoff' => true,
                'overrides_count' => $overrides->count(),
                'notice' => 'Borrador derivado de los comprobantes importados. La liquidación 480–499 se estima sin diferimiento; el cierre, el arrastre de crédito y la presentación llegan en F5-02/F5-05 y requieren la firma del contador. Los casilleros se pueden confirmar manualmente mientras el período esté abierto; cada cambio exige motivo.',
            ],
            lines: array_values($lines),
            proportionality: $values['proportionality'],
            previous_periods: $this->previousPeriods($company, $year, $month, $kind),
            findings: $this->findings($company, $start, $end),
            profile: $profile,
            carry_forward: [
                'status' => $this->carryForwardStatus($carryForward),
                'declaration_id' => $carryForward[483]->declarationId,
                'period_label' => $carryForward[483]->periodLabel,
                'fields' => array_map(
                    static fn (CarryForwardData $carry): array => $carry->toArray(),
                    $carryForward,
                ),
            ],
            iva_nature: $values['iva_nature'],
            validation_findings: $this->validationFindings($lines, $profile),
            official_form: [
                'form_code' => Form104Draft::FORM_CODE,
                'resolution' => Form104OfficialForm::RESOLUTION,
                'groups' => Form104OfficialForm::describe(),
                'layout' => $this->layoutFor($visibility),
                'sections' => array_map(
                    static fn (array $section): array => [
                        'key' => $section['key'],
                        'title' => $section['title'],
                    ],
                    Form104OfficialForm::sections(),
                ),
            ],
        );
    }

    /**
     * Distribución del formulario ajustada al perfil del período.
     *
     * Las filas condicionales que el perfil no habilita (grises, diferimiento,
     * sustitutivas o bloques opcionales) no se dibujan, igual que en el portal
     * del SRI: así la grilla no muestra casilleros que no aplican al
     * contribuyente. Los totales en naranja son los únicos campos bloqueados.
     *
     * @param  array<string, bool>  $visibility
     * @return list<array<string, mixed>>
     */
    private function layoutFor(array $visibility): array
    {
        return array_map(
            static fn (array $group): array => [
                ...$group,
                'blocks' => array_values(array_filter(array_map(
                    static fn (array $block): array => [
                        ...$block,
                        'rows' => array_values(array_filter(
                            $block['rows'],
                            static fn (array $row): bool => ! array_key_exists('cells', $row)
                                || Form104OfficialForm::rowVisible($row, $visibility),
                        )),
                    ],
                    $group['blocks'],
                ), static fn (array $block): bool => $block['rows'] !== [])),
            ],
            Form104OfficialForm::layout(),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function aggregates(?FiscalPeriod $period): array
    {
        if (! $period instanceof FiscalPeriod) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = PeriodAggregate::query()
            ->where('fiscal_period_id', $period->id)
            ->get()
            ->map(static fn (PeriodAggregate $row): array => [
                'direction' => (string) $row->direction,
                'iva_nature' => (string) ($row->iva_nature ?? ''),
                'document_type' => (string) $row->document_type,
                'payment_type' => (string) ($row->payment_type ?? 'unspecified'),
                'tax_code' => (string) $row->tax_code,
                'sri_percentage_code' => (string) $row->sri_percentage_code,
                'rate' => (string) $row->rate,
                'base_cents' => (int) $row->base_cents,
                'tax_cents' => (int) $row->tax_cents,
                'retention_cents' => (int) $row->retention_cents,
                'documents_count' => (int) $row->documents_count,
            ])
            ->values()
            ->all();

        return $rows;
    }

    /**
     * Cifras intermedias del formulario, calculadas una sola vez.
     *
     * El bloque del 5 % solo tiene casilleros propios en los rulesets que lo
     * contemplan. Cuando el período es anterior, sus bases e IVA se agrupan con
     * la tarifa general en 401/421/429 y 500/520/529, como exige el formulario
     * de esa fecha.
     *
     * @param  list<array<string, mixed>>  $aggregates
     * @param  array<int|string, CarryForwardData>  $carryForward
     * @return array<string, mixed>
     */
    private function values(
        Company $company,
        array $aggregates,
        Form104Ruleset $ruleset,
        Carbon $start,
        Carbon $end,
        array $carryForward,
    ): array {
        $sales = $this->iva($aggregates, 'sales', $ruleset->hasFivePercentSales());
        $purchases = $this->iva($aggregates, 'purchases', $ruleset->hasFivePercentPurchases());
        $ivaNature = $this->ivaNature($company, $aggregates, $start, $end);

        // Ventas gravadas a tarifa general: 401 base e 421 IVA. Si el ruleset
        // separa el 5 %, ese bloque sale de aquí y va a 425/445.
        $gravadasBase = $sales['general']['base_cents'];
        $gravadasIva = $sales['general']['tax_cents'];

        $fiveBase = $sales['five']['base_cents'];
        $fiveIva = $sales['five']['tax_cents'];

        // El 0 % no se puede repartir entre 403/404/405/406 sin clasificación
        // contable, pero sí sumarlo al total bruto (409), que no depende del
        // derecho a crédito.
        $zeroBase = $sales['zero']['base_cents'];

        // No objeto (6) y exento (7) no forman parte de la base gravada: el
        // formulario los reporta en 431/441 (ventas) y 531/541 (compras).
        $salesNotObjectBase = $sales['no_object']['base_cents'] + $sales['exempt']['base_cents'];
        $purchasesNoObjectBase = $purchases['no_object']['base_cents'];
        $purchasesExemptBase = $purchases['exempt']['base_cents'];

        $comprasIva = $purchases['general']['tax_cents'] + $purchases['five']['tax_cents'];

        $adjustments = $this->adjustments($company, $start, $end);

        // Neto por tarifa de las notas de crédito/débito relacionadas con el
        // documento modificado: una NC resta del neto y del IVA, nunca del
        // bruto (matriz-reglas-104, regla transversal 3).
        $relatedBase = $this->relatedAdjustmentBase($adjustments, $ruleset);

        // Totales del período: 409 y 429 salen de los comprobantes; 419 y 411
        // usan la base bruta menos las notas relacionadas de la misma tarifa
        // cuando existen. Sin notas relacionadas se cae al bruto del período.
        $gravadasNet = $gravadasBase - $relatedBase['general'];
        $fiveNet = $fiveBase - $relatedBase['five'];
        $zeroNet = $zeroBase - $relatedBase['zero'];
        $comprasFiveNet = $purchases['five']['base_cents'] - $relatedBase['five'];
        $salesNotObjectNet = $salesNotObjectBase - ($relatedBase['no_object'] ?? 0) - ($relatedBase['exempt'] ?? 0);
        $purchasesZeroNet = $purchases['zero']['base_cents'] - ($relatedBase['zero'] ?? 0);
        $notObjectNet = $purchasesNoObjectBase - ($relatedBase['no_object'] ?? 0);
        $exemptNet = $purchasesExemptBase - ($relatedBase['exempt'] ?? 0);

        $totalSalesNet = $gravadasNet + $fiveNet + $zeroNet;
        $totalSalesTaxNet = $gravadasIva + $fiveIva - ($relatedBase['tax_general'] + $relatedBase['tax_five']);

        // ISD exportadores (700-702): los agregados no identifican si el
        // contribuyente es exportador habitual ni el ISD pagado; no se asume
        // cero y el contador lo confirma por override.
        $isdIsExporter = false;

        // Regla general del IVA devengado: si no se difiere el impuesto de las
        // ventas a crédito (Art. 67 LRTI), la porción exigible del mes es el
        // total generado y no hay arrastre. El arrastre real solo se conoce al
        // cerrar la declaración anterior (F5-05); hasta entonces se asume 0 y
        // se marca como estimación para firma.
        $totalSalesTax = $gravadasIva + $fiveIva;

        // F5-09f: 483 sale del 485 de la declaración cerrada anterior. Si no
        // hay declaración previa local el casillero queda sin fuente (ver
        // `carriedForwardLine`); no se asume un cero silencioso.
        $carriedForwardKnown = $carryForward[483]->hasSource();
        $carriedForward = $carriedForwardKnown ? $carryForward[483]->valueCents : 0;
        $liquidable = $totalSalesTax;
        $deferred = 0;
        $totalLiquidable = $carriedForward + $liquidable;

        // 480/481: solo las ventas gravadas (tarifa distinta de 0, 6 y 7) se
        // separan por forma de pago. Los comprobantes sin `<pagos>` no se
        // asumen de contado: quedan como base no clasificada y el casillero se
        // marca incompleto para revisión.
        $paymentSplit = $this->salesPaymentSplit($aggregates);

        // Conteos de comprobantes del período (F5-09h).
        $counts = $this->documentCounts($company, $start, $end);

        return [
            'sales' => $sales,
            'purchases' => $purchases,
            'withholdings' => $this->withholdings($aggregates),
            'counts' => $counts,
            'gravadas_base' => $gravadasBase,
            'gravadas_iva' => $gravadasIva,
            'five_base' => $fiveBase,
            'five_iva' => $fiveIva,
            'compras_iva' => $comprasIva,
            'compras_five_base' => $purchases['five']['base_cents'],
            'compras_five_net' => $comprasFiveNet,
            'compras_five_iva' => $purchases['five']['tax_cents'],
            'purchases_zero_net' => $purchasesZeroNet,
            'total_sales_base' => $gravadasBase + $fiveBase + $zeroBase,
            'total_sales_tax' => $totalSalesTax,
            'sales_not_object_base' => $salesNotObjectBase,
            'purchases_no_object_base' => $purchasesNoObjectBase,
            'purchases_exempt_base' => $purchasesExemptBase,
            'related_base' => $relatedBase,
            'total_sales_net' => $totalSalesNet,
            'total_sales_tax_net' => $totalSalesTaxNet,
            'gravadas_net' => $gravadasNet,
            'five_net' => $fiveNet,
            'zero_net' => $zeroNet,
            'not_object_net' => $notObjectNet,
            'exempt_net' => $exemptNet,
            'sales_not_object_net' => $salesNotObjectNet,
            'isd_is_exporter' => $isdIsExporter,
            'carry_forward' => $carryForward,
            'carried_forward_known' => $carriedForwardKnown,
            'carried_forward_483' => $carriedForward,
            'liquidable_484' => $liquidable,
            'deferred_485' => $deferred,
            'total_liquidable_499' => $totalLiquidable,
            'cash_sales_base' => $paymentSplit['cash_base'],
            'credit_sales_base' => $paymentSplit['credit_base'],
            'unclassified_sales_base' => $paymentSplit['unclassified_base'],
            'zero_with_credit' => $zeroBase,
            'iva_nature' => $ivaNature,
            'adjustments' => $adjustments,
            'proportionality' => [
                'sales_zero' => $zeroBase,
                'sales_general' => $gravadasBase + $fiveBase,
                'sales_variable' => null,
                'proportionality_factor' => null,
                'proportionality_complement' => null,
                'purchases_common_tax_to_credit' => null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  Collection<string, FormLine>  $catalog
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function line(
        string $section,
        array $field,
        $catalog,
        array $values,
        array $periodFilter,
        Form104Ruleset $ruleset,
        string $group,
        string $block,
        bool $visible,
    ): array {
        /** @var FormLine|null $catalogLine */
        $catalogLine = $catalog->get($field['field']);

        $base = [
            'field' => $field['field'],
            'line_code' => $field['field'],
            'section' => $section,
            'group' => $group,
            'block' => $block,
            'column' => (string) ($field['column'] ?? 'value'),
            'span' => (int) ($field['span'] ?? 3),
            'row' => (int) ($field['row'] ?? 1),
            'visible' => $visible,
            'label' => $field['label'],
            'data_type' => $field['data_type'],
            'is_required' => $catalogLine instanceof FormLine && $catalogLine->is_required,
            'value_cents' => null,
            'amount_cents' => null,
            'base_cents' => null,
            'rate' => null,
            'applies_to' => 'pending',
            'sources' => [],
            'requires_signoff' => false,
            'unavailable' => false,
            'manual' => $field['line_code'] === null,
            'overridden' => false,
            'override_reason' => null,
            'override' => null,
            'note' => null,
        ];

        if ($field['line_code'] === null) {
            return $this->manual($base, 'Dato que no proviene de comprobantes (pago previo, intereses, multas o notas de crédito del SRI). Se completa en F5-02.');
        }

        return match ($field['field']) {
            // Ventas gravadas. Solo se muestra una aproximación en el campo
            // ordinario; la clasificación de activos y los ajustes pendientes
            // impiden presentar los demás campos como cifras finales.
            '401' => $this->amount($base, $values['gravadas_base'], 'ventas', $periodFilter, $ruleset->hasFivePercentSales()
                ? 'Provisional: base gravada a tarifa general. Excluye el 5 % (425) y el 0 % (403-406). El agregado no separa activos fijos.'
                : 'Provisional: base gravada. El ruleset del período no separa el 5 %, así que incluye esa tarifa. El agregado no separa activos fijos.', requiresSignoff: true),
            '402' => $this->natureLine($base, $values['iva_nature'], 'sales', 'fixed_asset_general', 'base_cents', $periodFilter, 'activos fijos gravados tarifa general'),
            '411' => $this->adjustmentNetByRate($base, $values['adjustments'], 'general', $values['gravadas_net'],
                'Ventas locales netas gravadas tarifa diferente de cero'),
            '412' => $this->unavailable($base, 'No se identifica qué ventas netas corresponden a activos fijos; requiere clasificación por comprobante.'),
            '413', '414' => $this->unavailable($base, 'El valor neto 0 % sin derecho requiere clasificar la operación y aplicar notas de crédito (F5-02/F5-09).'),
            '421' => $this->adjustmentTaxByRate($base, $values['adjustments'], 'general', $values['gravadas_iva'],
                'IVA generado en ventas locales gravadas tarifa diferente de cero'),
            '422' => $this->unavailable($base, 'No se identifica el IVA de ventas de activos fijos por separado.'),
            '423' => $this->adjustmentTaxByRate($base, $values['adjustments'], 'general', $values['gravadas_iva'],
                'IVA de la diferencia entre ventas y notas de crédito con distinta tarifa'),
            '425' => $ruleset->hasFivePercentSales()
                ? $this->amount($base, $values['five_base'], 'ventas', $periodFilter, 'Base de ventas al 5 % del período; el neto (435) queda pendiente de notas de crédito.', requiresSignoff: true)
                : $this->notApplicable($base, 'El ruleset del período no tiene casillero propio para el 5 %; esas ventas se agrupan en 401/421.'),
            '429' => $this->amount($base, $values['total_sales_tax_net'], 'ventas', $periodFilter, 'Total de IVA generado en ventas (421 + 445), neto de notas de crédito relacionadas. El 422 de activos fijos sigue pendiente.', requiresSignoff: true),
            '435' => $ruleset->hasFivePercentSales()
                ? $this->adjustmentNetByRate($base, $values['adjustments'], 'five', $values['five_net'],
                    'Ventas locales netas gravadas tarifa 5 % de materiales de construcción')
                : $this->notApplicable($base, 'El ruleset del período no tiene casillero propio para el 5 %; esas ventas se agrupan en 411.'),
            '445' => $ruleset->hasFivePercentSales()
                ? $this->adjustmentTaxByRate($base, $values['adjustments'], 'five', $values['five_iva'],
                    'IVA generado en ventas locales gravadas tarifa 5 %')
                : $this->notApplicable($base, 'El ruleset del período no tiene casillero propio para el 5 %; ese IVA se agrupa en 421.'),
            '403' => $this->natureLine($base, $values['iva_nature'], 'sales', 'zero_without_credit', 'base_cents', $periodFilter, 'ventas 0 % sin derecho a crédito'),
            '404' => $this->natureLine($base, $values['iva_nature'], 'sales', 'fixed_asset_zero_without_credit', 'base_cents', $periodFilter, 'ventas de activos fijos 0 % sin derecho'),
            '405' => $this->natureLine($base, $values['iva_nature'], 'sales', 'zero_with_credit', 'base_cents', $periodFilter, 'ventas 0 % con derecho a crédito'),
            '406' => $this->natureLine($base, $values['iva_nature'], 'sales', 'fixed_asset_zero_with_credit', 'base_cents', $periodFilter, 'ventas de activos fijos 0 % con derecho'),
            '415', '416', '417', '418' => $this->unavailable($base, 'Valor neto de la naturaleza confirmada: requiere aplicar notas de crédito/débito relacionadas por naturaleza (F5-09d).'),
            '407' => $this->natureLine($base, $values['iva_nature'], 'sales', 'export_goods', 'base_cents', $periodFilter, 'exportaciones de bienes'),
            '408' => $this->natureLine($base, $values['iva_nature'], 'sales', 'export_services', 'base_cents', $periodFilter, 'exportaciones de servicios'),
            '409' => $this->amount($base, $values['total_sales_base'], 'ventas', $periodFilter, 'Total bruto de ventas: general + 5 % + 0 %. No incluye 431/441 (no objeto o exentas); las exportaciones se clasifican por perfil antes de declarar.', requiresSignoff: true),
            '419' => $this->amount($base, $values['total_sales_net'], 'ventas', $periodFilter, 'Total neto de ventas: 411 + 413 + 415 + 416 + 417 + 418 + 435. Se calcula con las notas de crédito/débito relacionadas por tarifa; los 0 % sin derecho y las exportaciones pendientes de clasificar se confirmarán en la siguiente revisión.', requiresSignoff: true),
            '431' => $this->amount($base, $this->natureSum($values['iva_nature'], 'sales', ['not_object', 'exempt'], 'base_cents')
                ?? $values['sales_not_object_base'], 'ventas', $periodFilter, 'Transferencias no objeto (6) o exentas (7), valor bruto. El neto (441) requiere aplicar notas de crédito.'),
            '441' => $this->adjustmentNetByRate($base, $values['adjustments'], 'not_object', $values['sales_not_object_net'],
                'Transferencias no objeto o exentas de IVA'),

            // Liquidación del IVA en el mes.
            '480' => $this->paymentLine($base, $values['cash_sales_base'], 'ventas', [...$periodFilter, 'payment_type' => 'cash'], 'Transferencias gravadas tarifa distinta de 0 % a contado, según el bloque <pagos>.', $values['unclassified_sales_base']),
            '481' => $this->paymentLine($base, $values['credit_sales_base'], 'ventas', [...$periodFilter, 'payment_type' => 'credit'], 'Transferencias gravadas tarifa distinta de 0 % a crédito (plazo mayor a cero), según el bloque <pagos>. El neto exigido es 411 + 412 + 435.', $values['unclassified_sales_base']),
            '482' => $this->amount($base, $values['total_sales_tax'], 'ventas', $periodFilter, 'Trasládese el 429. Sujeto a conciliación y a la clasificación de activos fijos y notas de crédito.', requiresSignoff: true),
            '483' => $this->carriedForwardLine($base, $field['field'], $values['carry_forward'], $periodFilter),
            '484' => $this->derived($base, $values['liquidable_484'], 'Estimación sin diferimiento: la porción exigible del mes equivale al total generado. Si aplica el Art. 67 LRTI, capturar 480/481 y el arrastre antes de declarar.'),
            '485' => $this->derived($base, $values['deferred_485'], 'Impuesto diferido al próximo mes. Es 0 cuando no aplica diferimiento; se recalcula al cerrar la declaración (F5-05).'),
            '499' => $this->derived($base, $values['total_liquidable_499'], 'Estimación sin diferimiento: 483 + 484. Requiere conciliación y firma antes de presentar.'),

            // Adquisiciones.
            '500' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'general_with_credit', 'base_cents', $periodFilter, 'adquisiciones gravadas general con derecho a crédito'),
            '501' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'fixed_asset_with_credit', 'base_cents', $periodFilter, 'adquisiciones de activos fijos gravados con derecho'),
            '502' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'general_without_credit', 'base_cents', $periodFilter, 'adquisiciones gravadas sin derecho a crédito'),
            '503' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'import_services', 'base_cents', $periodFilter, 'importaciones de servicios'),
            '504' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'import_goods', 'base_cents', $periodFilter, 'importaciones de bienes'),
            '505' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'import_fixed_asset', 'base_cents', $periodFilter, 'importaciones de activos fijos'),
            '506' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'import_zero', 'base_cents', $periodFilter, 'importaciones 0 %'),
            '507' => ($zeroNature = $this->natureSum($values['iva_nature'], 'purchases', ['zero_percent'], 'base_cents')) !== null
                ? $this->amount($base, $zeroNature, 'compras', $periodFilter, 'Adquisiciones y pagos (incluye activos fijos) gravados tarifa 0 %, base confirmada por naturaleza IVA.', requiresSignoff: true)
                : $this->adjustmentNetByRate($base, $values['adjustments'], 'zero', $values['purchases_zero_net'],
                    'Adquisiciones y pagos (incluye activos fijos) gravados tarifa 0 %'),
            '531' => $this->amount($base, $this->natureSum($values['iva_nature'], 'purchases', ['not_object'], 'base_cents')
                ?? $values['purchases_no_object_base'], 'compras', $periodFilter, 'Adquisiciones no objeto de IVA (código 6), valor bruto; el neto (541) requiere notas de crédito.'),
            '532' => $this->amount($base, $this->natureSum($values['iva_nature'], 'purchases', ['exempt'], 'base_cents')
                ?? $values['purchases_exempt_base'], 'compras', $periodFilter, 'Adquisiciones exentas de IVA (código 7), valor bruto; el neto (542) requiere notas de crédito.'),
            '541' => $this->adjustmentNetByRate($base, $values['adjustments'], 'no_object', $values['not_object_net'],
                'Adquisiciones no objeto de IVA'),
            '542' => $this->adjustmentNetByRate($base, $values['adjustments'], 'exempt', $values['exempt_net'],
                'Adquisiciones exentas de IVA'),
            '508' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'rimpe_popular', 'base_cents', $periodFilter, 'adquisiciones a RIMPE Negocio Popular'),
            '509' => $this->unavailable($base, 'El total depende de adquisiciones que aún no se pueden clasificar por naturaleza IVA ni separar entre locales e importadas.'),
            '510', '511' => $this->unavailable($base, 'El valor neto requiere clasificar el derecho a crédito y los activos fijos, y ajustar notas de crédito (F5-02/F5-09).'),
            '512' => $this->unavailable($base, 'El valor neto de compras sin derecho a crédito requiere clasificar el derecho a crédito (F5-09).'),
            '513', '514', '515', '516' => $this->unavailable($base, 'El valor neto de importaciones requiere identificar la importación y la naturaleza IVA (F5-02/F5-09).'),
            '517' => $this->adjustmentNetByRate($base, $values['adjustments'], 'zero', $values['purchases_zero_net'],
                'Adquisiciones y pagos netos gravados tarifa 0 %'),
            '518' => $this->unavailable($base, 'El neto de adquisiciones a RIMPE Negocio Popular requiere aplicar notas de crédito (F5-02).'),
            '520' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'general_with_credit', 'tax_cents', $periodFilter, 'IVA de adquisiciones gravadas general con derecho'),
            '521' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'fixed_asset_with_credit', 'tax_cents', $periodFilter, 'IVA de adquisiciones de activos fijos con derecho'),
            '522' => $this->natureLine($base, $values['iva_nature'], 'purchases', 'general_without_credit', 'tax_cents', $periodFilter, 'IVA de adquisiciones gravadas sin derecho'),
            '526' => $this->adjustmentTaxByRate($base, $values['adjustments'], 'general', $values['compras_iva'],
                'IVA de la diferencia entre adquisiciones y notas de crédito con distinta tarifa'),
            '519' => $this->unavailable($base, 'El total neto depende de clasificar las adquisiciones y ajustar notas de crédito (F5-02/F5-09).'),
            '529' => $this->amount($base, $values['compras_iva'], 'compras', $periodFilter, 'Total IVA generado en adquisiciones y pagos, incluido el 5 %.'),
            '540' => $ruleset->hasFivePercentPurchases()
                ? $this->amount($base, $values['compras_five_base'], 'compras', $periodFilter, 'Base de compras al 5 % del período; el neto (550) queda pendiente de notas de crédito.', requiresSignoff: true)
                : $this->notApplicable($base, 'El ruleset del período no tiene casillero propio para compras al 5 %; esas compras se agrupan en 500/520.'),
            '550' => $ruleset->hasFivePercentPurchases()
                ? $this->adjustmentNetByRate($base, $values['adjustments'], 'five', $values['compras_five_net'],
                    'Adquisiciones locales netas gravadas tarifa 5 % de materiales de construcción')
                : $this->notApplicable($base, 'El ruleset del período no tiene casillero propio para compras al 5 %; se agrupan en 510.'),
            '560' => $ruleset->hasFivePercentPurchases()
                ? $this->amount($base, $values['compras_five_iva'], 'compras', $periodFilter, 'IVA de compras al 5 %; se prorratea por 563 en el 564 salvo derecho pleno firmado.', requiresSignoff: true)
                : $this->notApplicable($base, 'El ruleset del período no tiene casillero propio para compras al 5 %; ese IVA se agrupa en 520.'),
            '563' => $this->amount($base, null, 'ventas', $periodFilter, self::NOTE_563, requiresSignoff: true),
            '564' => $this->unavailable($base, 'El crédito requiere la naturaleza IVA de las compras (520-526) y el factor 563: clasificación de naturaleza IVA (F5-09).'),

            // Resumen impositivo.
            '601', '602', '620', '699' => $this->unavailable($base, 'El resumen impositivo depende de la liquidación del mes, los saldos del mes anterior y la firma del contador (F5-02).'),
            '603', '604', '610', '611', '612', '613', '614' => $this->unavailable($base, 'Compensaciones, ajustes y saldos del mes anterior: llegan con el ciclo de vida de la declaración (F5-02/F5-05).'),
            // F5-09f: arrastre de la declaración cerrada anterior. 605/606/607/608
            // y 618/619 son de solo lectura en el período actual; si no hay
            // declaración previa local, quedan sin fuente (el contador confirma
            // el saldo por override).
            '605', '606', '607', '608' => $this->carriedForwardLine(
                $base,
                $field['field'],
                $values['carry_forward'],
            ),
            '615', '617' => $this->unavailable($base, 'El saldo que pasa al próximo período se determina al cerrar la declaración (F5-02/F5-05).'),
            '618', '619' => $this->unavailable($base, 'Saldo por compensación con medio electrónico o zonas afectadas: llega con el cierre de la declaración (F5-02/F5-05).'),
            '609' => $this->amount($base, $values['withholdings']['iva_received'], 'compras', $periodFilter, 'Retenciones de IVA recibidas; revisar comprobantes antes de declarar.', requiresSignoff: true),
            '621' => $this->unavailable($base, 'Aplica solo a ejercicios anteriores a 2013.'),

            // Agente de retención del IVA.
            '721', '723', '725', '727', '729', '731' => $this->retention($base, $field['field'], $values['withholdings']['by_rate'], $periodFilter),
            '799' => $this->amount($base, $values['withholdings']['iva_issued'], 'compras', $periodFilter, 'Total impuesto retenido en comprobantes emitidos; revisar antes de declarar.', requiresSignoff: true),
            '800' => $this->unavailable($base, 'Devolución provisional de IVA: requiere la información de compensaciones (F5-02).'),
            '801' => $this->unavailable($base, 'El total a pagar por retención depende de las compensaciones del campo 800 (F5-02).'),

            // Total consolidado y pago.
            '859' => $this->unavailable($base, 'Total consolidado: depende de 699 y 801, que se completan en F5-02.'),
            '902', '999' => $this->unavailable($base, 'El pago depende de la declaración cerrada (F5-02/F5-05).'),

            // Casilleros incorporados en F5-09a. Ninguno se presenta como
            // cero: requieren perfil, clasificación de naturaleza IVA o el
            // cierre de la declaración anterior.
            '203' => $this->unavailable($base, 'Tarifa reducida seleccionada (turismo / variable): requiere el perfil tributario del período (F5-09b).'),
            '410', '430' => $this->unavailable($base, 'Tarifa variable por decreto: requiere perfil de la operación y clasificación de naturaleza IVA (F5-09b/F5-09c).'),
            '424' => $this->unavailable($base, 'Ajuste a favor por notas de crédito con tarifa mayor: requiere la relación NC/documento y la regla de compensación (F5-09d/F5-09c).'),
            '434' => $this->unavailable($base, 'Reembolsos como intermediario: requiere el dato de la operación (F5-02).'),
            '444', '454' => $this->unavailable($base, 'Reembolsos como intermediario (neto e IVA): requiere el dato de la operación (F5-02).'),
            '111' => $this->countLine($base, $values['counts']['issued'], 'ventas', $periodFilter, 'Comprobantes de venta emitidos en el período (facturas, liquidaciones y notas).'),
            '113' => $this->countLine($base, $values['counts']['issued_cancelled'], 'ventas', $periodFilter, 'Comprobantes de venta anulados en el período.'),
            '115' => $this->countLine($base, $values['counts']['received'], 'compras', $periodFilter, 'Comprobantes de compra recibidos en el período (facturas, liquidaciones y notas).'),
            '117' => $this->countLine($base, $values['counts']['received_cancelled'], 'compras', $periodFilter, 'Comprobantes de compra anulados en el período.'),
            '119' => $this->countLine($base, $values['counts']['withholdings_received'], 'compras', $periodFilter, 'Comprobantes de retención recibidos en el período.'),
            '442', '443', '453' => $this->unavailable($base, 'Notas de crédito por compensar al próximo mes: requiere la relación NC/documento y la regla de compensación (F5-09d).'),
            '486', '487' => $this->unavailable($base, 'Diferimiento o ajuste de ventas a crédito: requiere captura del contador y el cierre de la liquidación (F5-02/F5-05).'),
            '527', '530', '533', '534', '565' => $this->unavailable($base, 'Tarifa variable o 5 % en adquisiciones: requiere clasificación de naturaleza IVA por ítem (F5-09c).'),
            '622', '623', '624', '625' => $this->unavailable($base, 'IVA pagado y no compensado que se carga al gasto: llega con el cierre de la declaración anterior (F5-05).'),
            '700', '701', '702' => $this->isdLine($base, $field['field'], $values),
            '802' => $this->unavailable($base, 'Compensación con retenciones: tope 802 ≤ 731 y ≤ 522; requiere el dato de compensaciones del período y la firma del contador (F5-02).'),

            default => $this->unavailable($base, 'Casillero sin regla de cálculo en el borrador de F4-09.'),
        };
    }

    /**
     * Aplica la cifra confirmada por el contador sobre el casillero calculado.
     *
     * El valor automático no desaparece: se reemplaza en la vista y el
     * override viaja con su autor, motivo y fecha para que la declaración y la
     * reconciliación puedan auditarlo. Un casillero confirmado deja de estar
     * `unavailable` y deja de pedir firma: la firma ya está en el override.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function applyOverride(array $line, Form104LineOverride $override): array
    {
        return [
            ...$line,
            'value_cents' => $override->value_cents,
            'amount_cents' => $override->value_cents,
            'applies_to' => 'manual',
            'requires_signoff' => false,
            'unavailable' => false,
            'manual' => false,
            'overridden' => true,
            'override_reason' => $override->reason,
            'override' => [
                'id' => $override->id,
                'reason' => $override->reason,
                'value_cents' => $override->value_cents,
                'created_by' => $override->created_by,
                'updated_by' => $override->updated_by,
                'updated_at' => $override->updated_at?->toIso8601String(),
            ],
            'note' => sprintf('Valor confirmado por el contador: %s', $override->reason),
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function amount(
        array $base,
        ?int $cents,
        string $direction,
        array $periodFilter,
        ?string $note,
        bool $requiresSignoff = false,
    ): array {
        return [
            ...$base,
            'value_cents' => $cents,
            'amount_cents' => $cents,
            'applies_to' => $direction,
            'sources' => [
                [
                    'type' => 'fiscal_documents',
                    'key' => $direction,
                    'label' => $direction === 'ventas'
                        ? 'Ver comprobantes de venta del período'
                        : 'Ver comprobantes de compra del período',
                    'filter' => [...$periodFilter, 'direction' => $direction],
                ],
            ],
            'requires_signoff' => $requiresSignoff,
            'note' => $note,
        ];
    }

    /**
     * Casillero de retención del IVA por tarifa (721 a 731).
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, int>  $byRate
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function retention(array $base, string $field, array $byRate, array $periodFilter): array
    {
        $cents = $byRate[$field] ?? 0;

        // Una retención de IVA practicada con esa tarifa existe en el período:
        // el casillero refleja la cifra; si no hubo, se informa como cero
        // calculado en lugar de quedar sin fuente.
        return [
            ...$this->amount(
                $base,
                $cents,
                'compras',
                $periodFilter,
                $cents > 0
                    ? 'Retenciones de IVA practicadas con esta tarifa; revisar comprobantes antes de declarar.'
                    : 'El período no tiene retenciones practicadas con esta tarifa.',
                requiresSignoff: $cents > 0,
            ),
        ];
    }

    /**
     * Casillero de arrastre de la declaración cerrada anterior (F5-09f).
     *
     * `483` (de `485`), `605` (de `615`), `606` (de `617`), `607` (de `618`),
     * `608` (de `619`) y los saldos que pasan al período siguiente (`615`,
     * `617`, `618`, `619`) son de solo lectura: se copian del período anterior
     * y no se editan. Si no hay declaración previa local cerrada no se asume
     * cero: el casillero queda sin fuente y el contador lo confirma por
     * override.
     *
     * @param  array<string, mixed>  $base
     * @param  array<int|string, CarryForwardData>  $carryForward
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function carriedForwardLine(
        array $base,
        string $field,
        array $carryForward,
        array $periodFilter = [],
    ): array {
        $carry = $carryForward[$field] ?? null;
        $source = Form104CarryForward::sourceFor($field);

        if (! $carry instanceof CarryForwardData || ! $carry->hasSource()) {
            return $this->unavailable($base, sprintf(
                'Arrastre del campo %s de la declaración cerrada anterior: no hay declaración previa local o su saldo no se confirmó. No se asume cero; el contador puede confirmarlo por override.',
                $source ?? '—',
            ));
        }

        $note = sprintf(
            'Arrastre no editable: %s de la declaración %s (%s). %s',
            $source,
            $carry->periodLabel ?? 'anterior',
            $carry->status === CarryForwardData::STATUS_CONFIRMED_ZERO ? 'confirmado en cero' : 'cerrada',
            $field === '483'
                ? 'Se suma al impuesto liquidable del período.'
                : 'Saldo de crédito o compensación del período anterior.',
        );

        $line = $field === '483'
            ? $this->derived($base, $carry->valueCents, $note)
            : $this->carriedAmount($base, $carry, $note, $periodFilter);

        $line['readonly'] = true;
        $line['carry_forward'] = [
            'source_field' => $source,
            'declaration_id' => $carry->declarationId,
            'period_label' => $carry->periodLabel,
            'status' => $carry->status,
        ];

        return $line;
    }

    /**
     * Casillero 605-608: saldo arrastrado del período anterior.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function carriedAmount(array $base, CarryForwardData $carry, string $note, array $periodFilter): array
    {
        return $this->amount($base, $carry->valueCents, 'compras', $periodFilter, $note, requiresSignoff: false);
    }

    /**
     * Estado agregado del arrastre: `pending` si no se encontró la
     * declaración cerrada anterior; si se encontró, `completed` cuando al
     * menos un casillero trae cifra conocida y `confirmed_zero` si ninguno la
     * trae. El detalle por casillero vive en `fields`.
     *
     * @param  array<int|string, CarryForwardData>  $carryForward
     */
    private function carryForwardStatus(array $carryForward): string
    {
        $declarationIds = array_filter(array_map(
            static fn (CarryForwardData $carry): ?int => $carry->declarationId,
            $carryForward,
        ));

        if ($declarationIds === []) {
            return CarryForwardData::STATUS_PENDING;
        }

        foreach ($carryForward as $carry) {
            if ($carry->hasSource()) {
                return CarryForwardData::STATUS_COMPLETED;
            }
        }

        return CarryForwardData::STATUS_CONFIRMED_ZERO;
    }

    /**
     * Casilleros de ISD de exportadores (F5-09f): `702` solo tiene sentido si
     * `700 > 0`; sin el dato del perfil de exportador no se presenta cifra.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function isdLine(array $base, string $field, array $values): array
    {
        if (($values['isd_is_exporter'] ?? false) !== true) {
            $line = $this->unavailable($base, 'ISD exportadores: no hay en el período una venta de exportación que identifique al contribuyente como exportador habitual; no se asume cero.');

            if ($field === '702') {
                $line['note'] = 'Proporción del ingreso neto de divisas: solo aplica si 700 > 0.';
            }

            return $line;
        }

        return $this->unavailable($base, 'ISD exportadores: la venta de exportación existe, pero el ISD pagado y su proporción deben capturarse en el período (F5-02).');
    }

    /**
     * Base de las notas de crédito/débito relacionadas, agrupada por la tasa
     * de porcentaje del IVA para que cada casillero neto salga de su propia
     * tarifa.
     *
     * @param  array<string, mixed>  $adjustments
     * @return array{general: int, five: int, zero: int, no_object: int, exempt: int, tax_general: int, tax_five: int}
     */
    private function relatedAdjustmentBase(array $adjustments, Form104Ruleset $ruleset): array
    {
        $result = [
            'general' => 0,
            'five' => 0,
            'zero' => 0,
            'no_object' => 0,
            'exempt' => 0,
            'tax_general' => 0,
            'tax_five' => 0,
        ];

        $related = is_array($adjustments['related'] ?? null) ? $adjustments['related'] : [];
        $baseByCode = is_array($related['base_cents'] ?? null) ? $related['base_cents'] : [];
        $taxByCode = is_array($related['tax_cents'] ?? null) ? $related['tax_cents'] : [];

        foreach ($baseByCode as $code => $cents) {
            $code = (string) $code;

            if ($code === '5' && $ruleset->hasFivePercentSales()) {
                $result['five'] += (int) $cents;

                continue;
            }

            if ($code === '5') {
                $result['general'] += (int) $cents;

                continue;
            }

            if (in_array($code, self::ZERO_PERCENTAGE_CODES, true)) {
                $result['zero'] += (int) $cents;

                continue;
            }

            if ($code === self::NOT_OBJECT_PERCENTAGE_CODE) {
                $result['no_object'] += (int) $cents;

                continue;
            }

            if ($code === self::EXEMPT_PERCENTAGE_CODE) {
                $result['exempt'] += (int) $cents;

                continue;
            }

            $result['general'] += (int) $cents;
        }

        foreach ($taxByCode as $code => $cents) {
            $code = (string) $code;

            if ($code === '5' && $ruleset->hasFivePercentSales()) {
                $result['tax_five'] += (int) $cents;

                continue;
            }

            if (in_array($code, self::ZERO_PERCENTAGE_CODES, true) || in_array($code, [self::NOT_OBJECT_PERCENTAGE_CODE, self::EXEMPT_PERCENTAGE_CODE], true)) {
                continue;
            }

            $result['tax_general'] += (int) $cents;
        }

        return $result;
    }

    /**
     * Neto de un casillero de ventas/compras: el bruto del período menos las
     * notas relacionadas de la misma tarifa. Si no hay notas relacionadas, el
     * neto coincide con el bruto y se informa con su nota.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $adjustments
     * @return array<string, mixed>
     */
    private function adjustmentNetByRate(array $base, array $adjustments, string $rateKey, int $netCents, string $label): array
    {
        $hasRelated = is_array($adjustments['related'] ?? null)
            && is_array($adjustments['related']['base_cents'] ?? null)
            && $adjustments['related']['base_cents'] !== [];

        $note = $hasRelated
            ? sprintf('Valor neto: bruto del período menos notas de crédito/débito relacionadas de la tarifa %s (%s). Revisar la conciliación por comprobante antes de presentar.', $rateKey, $label)
            : sprintf('Valor neto: el período no tiene notas de crédito/débito relacionadas; coincide con el bruto de %s.', $label);

        return $this->amount($base, max(0, $netCents), (int) ($base['field'] ?? 0) >= 500 ? 'compras' : 'ventas', [], $note, requiresSignoff: true);
    }

    /**
     * IVA neto de un casillero de ventas/compras: el IVA bruto del período
     * menos el IVA de las notas relacionadas.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $adjustments
     * @return array<string, mixed>
     */
    private function adjustmentTaxByRate(array $base, array $adjustments, string $rateKey, int $grossTaxCents, string $label): array
    {
        $hasRelated = is_array($adjustments['related'] ?? null)
            && is_array($adjustments['related']['tax_cents'] ?? null)
            && $adjustments['related']['tax_cents'] !== [];

        $relatedTax = $hasRelated && is_array($adjustments['related']['tax_cents'] ?? null)
            ? array_sum(array_map('intval', $adjustments['related']['tax_cents']))
            : 0;

        $note = $hasRelated
            ? sprintf('IVA neto: IVA bruto del período menos el IVA de notas de crédito/débito relacionadas (%s). Revisar la conciliación de tarifas antes de presentar.', $label)
            : sprintf('IVA neto: el período no tiene notas de crédito/débito relacionadas; coincide con el IVA bruto de %s.', $label);

        return $this->amount($base, max(0, $grossTaxCents - $relatedTax), (int) ($base['field'] ?? 0) >= 500 ? 'compras' : 'ventas', [], $note, requiresSignoff: true);
    }

    /**
     * Valida `605 ≤ 615`, `606 ≤ 617`, `608 ≤ 619`, `802 ≤ 731` y `≤ 522`,
     * `700 > 0 ⇒ 702 > 0`, `601`/`602` mutuamente excluyentes y `890 > 0 ⇒ 104`.
     *
     * Las validaciones solo se emiten cuando ambos casilleros tienen cifra
     * conocida: un casillero sin fuente no se compara como si fuera cero.
     * La regla `890 > 0 ⇒ 104` se evalúa contra la respuesta de la pregunta 11
     * (declaración sustitutiva) del perfil del período.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $profile
     * @return list<array{code: string, field: string, message: string, severity: string}>
     */
    private function validationFindings(array $lines, array $profile): array
    {
        $byField = [];

        foreach ($lines as $line) {
            if (is_array($line) && is_string($line['field'] ?? null)) {
                $byField[$line['field']] = $line;
            }
        }

        $findings = [];
        $value = static fn (string $field): ?int => isset($byField[$field]) && is_array($byField[$field]) && is_int($byField[$field]['value_cents'] ?? null)
            ? $byField[$field]['value_cents']
            : null;

        $lessOrEqual = static function (string $left, string $right) use ($value, &$findings): void {
            $leftValue = $value($left);
            $rightValue = $value($right);

            if ($leftValue !== null && $rightValue !== null && $leftValue > $rightValue) {
                $findings[] = [
                    'code' => 'limit_exceeded',
                    'field' => $left,
                    'message' => sprintf('El casillero %s no puede superar el %s (%s > %s).', $left, $right, $leftValue, $rightValue),
                    'severity' => 'error',
                ];
            }
        };

        $lessOrEqual('605', '615');
        $lessOrEqual('606', '617');
        $lessOrEqual('608', '619');
        $lessOrEqual('802', '731');
        $lessOrEqual('802', '522');

        if (($value('700') ?? 0) > 0 && ($value('702') ?? 0) <= 0) {
            $findings[] = [
                'code' => 'isd_proportion_required',
                'field' => '702',
                'message' => 'Si el casillero 700 es mayor que cero, el 702 (proporción) debe ser mayor que cero.',
                'severity' => 'error',
            ];
        }

        $taxCaused = $value('601');
        $taxCredit = $value('602');

        if ($taxCaused !== null && $taxCredit !== null && $taxCaused > 0 && $taxCredit > 0) {
            $findings[] = [
                'code' => 'mutually_exclusive',
                'field' => '601',
                'message' => 'Los casilleros 601 (impuesto causado) y 602 (crédito aplicable) son mutuamente excluyentes.',
                'severity' => 'error',
            ];
        }

        $answers = is_array($profile['answers'] ?? null) ? $profile['answers'] : [];
        $substitute = $answers[IvaQuestion::SubstituteDeclaration->value] ?? null;
        $substituteAnswer = is_array($substitute) ? ($substitute['answer'] ?? null) : $substitute;

        if (($value('890') ?? 0) > 0 && $substituteAnswer !== true) {
            $findings[] = [
                'code' => 'substitute_paid_required',
                'field' => '890',
                'message' => 'Un pago previo (890) mayor que cero exige responder «Sí» a la pregunta 11 (declaración sustitutiva).',
                'severity' => 'error',
            ];
        }

        return $findings;
    }

    /**
     * Adjunta a cada casillero los hallazgos de validación que lo afectan.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $profile
     * @return list<array<string, mixed>>
     */
    private function withValidationFindings(array $lines, array $profile): array
    {
        $findings = $this->validationFindings($lines, $profile);

        if ($findings === []) {
            return $lines;
        }

        return array_map(static function (array $line) use ($findings): array {
            $related = array_values(array_filter(
                $findings,
                static fn (array $finding): bool => $finding['field'] === ($line['field'] ?? null),
            ));

            if ($related === []) {
                return $line;
            }

            $line['validation_errors'] = array_column($related, 'message');

            return $line;
        }, $lines);
    }

    /**
     * Casillero derivado de una fórmula, sin documento fuente directo.
     *
     * La liquidación del mes se estima con la regla de devengo mientras no se
     * registre el diferimiento ni el arrastre de la declaración anterior.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function derived(array $base, int $cents, string $note): array
    {
        return [
            ...$base,
            'value_cents' => $cents,
            'amount_cents' => $cents,
            'applies_to' => 'calculado',
            'requires_signoff' => true,
            'note' => $note,
        ];
    }

    /**
     * Casillero 480/481: base gravada de ventas por forma de pago.
     *
     * Si hay ventas gravadas sin dato de pago y la cifra clasificada es cero,
     * el casillero no se muestra como cero: queda sin fuente. Si hay una
     * cifra parcial, se muestra pero se advierte que el período tiene ventas
     * sin clasificar.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, string>  $filter
     * @return array<string, mixed>
     */
    private function paymentLine(
        array $base,
        int $cents,
        string $direction,
        array $filter,
        string $note,
        int $unclassifiedBase,
    ): array {
        if ($cents === 0 && $unclassifiedBase > 0) {
            return $this->unavailable(
                $base,
                $note.' No hay comprobantes con forma de pago identificada; el período tiene ventas gravadas sin dato de pago (F5-09e).',
            );
        }

        $line = $this->amount($base, $cents, $direction, $filter, $note, requiresSignoff: true);

        if ($unclassifiedBase > 0) {
            $line['note'] = $note.' El período tiene ventas gravadas sin dato de pago; la cifra está incompleta.';
        }

        return $line;
    }

    /**
     * Casillero que no existe en el ruleset del período.
     *
     * No es un cero: el formulario de esa fecha agrupa la operación en otro
     * casillero, y el valor ya está contado allí.
     *
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function notApplicable(array $base, string $note): array
    {
        return [
            ...$base,
            'applies_to' => 'not_applicable',
            'unavailable' => true,
            'note' => $note,
        ];
    }

    /**
     * Conteos informativos de comprobantes del período (F5-09h).
     *
     * Emitidos: facturas, liquidaciones de compra y notas de crédito/débito
     * emitidas; recibidos: facturas, liquidaciones de compra y notas recibidas;
     * retenciones recibidas: comprobantes de retención que le practicaron.
     * Los anulados se cuentan aparte cuando el comprobante está anulado.
     *
     * @return array{issued: int, issued_cancelled: int, received: int, received_cancelled: int, withholdings_received: int}
     */
    private function documentCounts(Company $company, Carbon $start, Carbon $end): array
    {
        $commercial = [
            SriDocumentType::FiscalDocument->value,
            SriDocumentType::PurchaseSettlement->value,
            SriDocumentType::CreditNote->value,
            SriDocumentType::DebitNote->value,
        ];

        $documents = FiscalDocument::query()
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->whereIn('document_type', [...$commercial, SriDocumentType::Withholding->value])
            ->get(['document_type', 'direction', 'status']);

        $issued = 0;
        $issuedCancelled = 0;
        $received = 0;
        $receivedCancelled = 0;
        $withholdingsReceived = 0;

        foreach ($documents as $document) {
            $type = $document->document_type->value;
            $cancelled = in_array((string) $document->status, ['cancelled', 'voided', 'anulada', 'anulado'], true);

            if ($type === SriDocumentType::Withholding->value) {
                if ($document->direction === FiscalDocument::DIRECTION_RECEIVED) {
                    $withholdingsReceived++;
                }

                continue;
            }

            if ($document->direction === FiscalDocument::DIRECTION_ISSUED) {
                $issued++;
                $issuedCancelled += $cancelled ? 1 : 0;
            } else {
                $received++;
                $receivedCancelled += $cancelled ? 1 : 0;
            }
        }

        return [
            'issued' => $issued,
            'issued_cancelled' => $issuedCancelled,
            'received' => $received,
            'received_cancelled' => $receivedCancelled,
            'withholdings_received' => $withholdingsReceived,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function countLine(array $base, int $value, string $direction, array $periodFilter, string $note): array
    {
        // Los conteos no son dinero: `value_cents` guarda el número entero de
        // comprobantes y la grilla lo muestra tal cual (`data_type = count`).
        return [
            ...$this->amount($base, $value, $direction, $periodFilter, $note),
            'data_type' => 'count',
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function unavailable(array $base, string $note): array
    {
        return [
            ...$base,
            'applies_to' => 'unavailable',
            'unavailable' => true,
            'note' => $note,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function manual(array $base, string $note): array
    {
        return [
            ...$base,
            'applies_to' => 'manual',
            'unavailable' => true,
            'note' => $note,
        ];
    }

    /**
     * Ajustes por notas de crédito y débito del período (F5-09d).
     *
     * Una nota con relación entra al ajuste del documento que modifica;
     * una sin relación queda aparte: el formulario la trata distinto según su
     * tarifa (543/544 por compensar al próximo mes) y no se puede presentar
     * como cero. Los importes se separan por código de porcentaje del SRI
     * porque los casilleros del 104 se reparten por tarifa.
     *
     * @return array<string, mixed>
     */
    private function adjustments(Company $company, Carbon $start, Carbon $end): array
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, FiscalDocument> $notes */
        $notes = FiscalDocument::query()
            ->with(['taxes', 'relatedDocuments'])
            ->where('company_id', $company->id)
            ->whereIn('document_type', [SriDocumentType::CreditNote, SriDocumentType::DebitNote])
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->get();

        $related = ['base_cents' => [], 'tax_cents' => []];
        $unrelated = ['base_cents' => [], 'tax_cents' => []];

        foreach ($notes as $note) {
            $bucket = $note->relatedDocuments->isNotEmpty() ? 'related' : 'unrelated';

            foreach ($note->taxes as $tax) {
                if ((string) $tax->tax_code !== self::IVA_TAX_CODE) {
                    continue;
                }

                $code = (string) $tax->sri_percentage_code;

                if ($bucket === 'related') {
                    $related['base_cents'][$code] = ($related['base_cents'][$code] ?? 0) + (int) $tax->base_cents;
                    $related['tax_cents'][$code] = ($related['tax_cents'][$code] ?? 0) + (int) $tax->amount_cents;

                    continue;
                }

                $unrelated['base_cents'][$code] = ($unrelated['base_cents'][$code] ?? 0) + (int) $tax->base_cents;
                $unrelated['tax_cents'][$code] = ($unrelated['tax_cents'][$code] ?? 0) + (int) $tax->amount_cents;
            }
        }

        return [
            'related' => $related,
            'unrelated' => $unrelated,
        ];
    }

    /**
     * Base gravada de ventas separada por forma de pago (480/481).
     *
     * Solo entran las tarifas distintas de 0 %, no objeto (6) y exento (7):
     * el formulario pide transferencias **gravadas** a contado y a crédito. La
     * base sin dato de pago no se reparte ni se asume contado; se devuelve
     * aparte para que el casillero se marque incompleto.
     *
     * @param  list<array<string, mixed>>  $aggregates
     * @return array{cash_base: int, credit_base: int, unclassified_base: int}
     */
    private function salesPaymentSplit(array $aggregates): array
    {
        $split = [
            'cash_base' => 0,
            'credit_base' => 0,
            'unclassified_base' => 0,
        ];

        foreach ($aggregates as $row) {
            if (($row['iva_nature'] ?? '') !== '') {
                continue;
            }

            if ($row['direction'] !== 'sales' || $row['tax_code'] !== self::IVA_TAX_CODE) {
                continue;
            }

            if (in_array($row['sri_percentage_code'], [
                ...self::ZERO_PERCENTAGE_CODES,
                self::NOT_OBJECT_PERCENTAGE_CODE,
                self::EXEMPT_PERCENTAGE_CODE,
            ], true)) {
                continue;
            }

            match ($row['payment_type']) {
                'cash' => $split['cash_base'] += $row['base_cents'],
                'credit' => $split['credit_base'] += $row['base_cents'],
                default => $split['unclassified_base'] += $row['base_cents'],
            };
        }

        return $split;
    }

    /**
     * Agregados por naturaleza IVA confirmada y estado de clasificación del
     * período (F5-09c).
     *
     * Las filas con `iva_nature` no vacío salen de los impuestos de línea
     * confirmados; las de cabecera (`iva_nature = ''`) no se mezclan. El
     * resumen expone pendientes y, si la clasificación está completa, la
     * conciliación contra los agregados de cabecera por dirección.
     *
     * @param  list<array<string, mixed>>  $aggregates
     * @return array<string, mixed>
     */
    private function ivaNature(Company $company, array $aggregates, Carbon $start, Carbon $end): array
    {
        $buckets = ['sales' => [], 'purchases' => []];
        $header = [
            'sales' => ['base_cents' => 0, 'tax_cents' => 0],
            'purchases' => ['base_cents' => 0, 'tax_cents' => 0],
        ];

        foreach ($aggregates as $row) {
            if (($row['tax_code'] ?? '') !== self::IVA_TAX_CODE) {
                continue;
            }

            $direction = (string) ($row['direction'] ?? '');

            if (! isset($header[$direction])) {
                continue;
            }

            if (($row['iva_nature'] ?? '') !== '') {
                $nature = (string) $row['iva_nature'];
                $buckets[$direction][$nature] ??= ['base_cents' => 0, 'tax_cents' => 0];
                $buckets[$direction][$nature]['base_cents'] += (int) $row['base_cents'];
                $buckets[$direction][$nature]['tax_cents'] += (int) $row['tax_cents'];

                continue;
            }

            $header[$direction]['base_cents'] += (int) $row['base_cents'];
            $header[$direction]['tax_cents'] += (int) $row['tax_cents'];
        }

        $documents = FiscalDocument::query()
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->get(['id', 'direction', 'document_type'])
            ->keyBy('id');

        $items = FiscalDocumentItem::query()
            ->whereHas('fiscal_document', static function ($query) use ($company, $start, $end): void {
                $query->where('company_id', $company->id)
                    ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()]);
            })
            ->get(['id', 'fiscal_document_id', 'subtotal_cents', 'iva_nature', 'iva_nature_status']);

        $total = $items->count();
        $confirmed = 0;
        $pending = 0;
        $pendingBase = ['sales' => 0, 'purchases' => 0];

        foreach ($items as $item) {
            if ($item->hasConfirmedIvaNature()) {
                $confirmed++;

                continue;
            }

            $pending++;
            $document = $documents->get($item->fiscal_document_id);
            $direction = $document instanceof FiscalDocument
                ? $document->document_type->tradeDirection($document->direction)
                : null;

            if ($direction !== null && isset($pendingBase[$direction])) {
                $pendingBase[$direction] += (int) $item->subtotal_cents;
            }
        }

        $complete = $total > 0 && $pending === 0;
        $reconciliation = ['balanced' => null];

        foreach (['sales', 'purchases'] as $direction) {
            $confirmedBase = array_sum(array_map(
                static fn (array $bucket): int => (int) $bucket['base_cents'],
                $buckets[$direction],
            ));
            $confirmedTax = array_sum(array_map(
                static fn (array $bucket): int => (int) $bucket['tax_cents'],
                $buckets[$direction],
            ));

            $reconciliation[$direction] = [
                'confirmed_base_cents' => $confirmedBase,
                'confirmed_tax_cents' => $confirmedTax,
                'header_base_cents' => $header[$direction]['base_cents'],
                'header_tax_cents' => $header[$direction]['tax_cents'],
                'diff_base_cents' => $confirmedBase - $header[$direction]['base_cents'],
                'diff_tax_cents' => $confirmedTax - $header[$direction]['tax_cents'],
            ];
        }

        if ($complete) {
            $reconciliation['balanced'] = $reconciliation['sales']['diff_base_cents'] === 0
                && $reconciliation['sales']['diff_tax_cents'] === 0
                && $reconciliation['purchases']['diff_base_cents'] === 0
                && $reconciliation['purchases']['diff_tax_cents'] === 0;
        }

        return [
            'items_total' => $total,
            'confirmed' => $confirmed,
            'pending' => $pending,
            'complete' => $complete,
            'pending_base_cents' => $pendingBase,
            'sales' => $buckets['sales'],
            'purchases' => $buckets['purchases'],
            'reconciliation' => $reconciliation,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $ivaNature
     * @param  array<string, string>  $periodFilter
     * @return array<string, mixed>
     */
    private function natureLine(
        array $base,
        array $ivaNature,
        string $direction,
        string $nature,
        string $measure,
        array $periodFilter,
        string $label,
    ): array {
        $buckets = is_array($ivaNature[$direction] ?? null) ? $ivaNature[$direction] : [];
        $bucket = is_array($buckets[$nature] ?? null) ? $buckets[$nature] : null;

        if ($bucket !== null) {
            $line = $this->amount(
                $base,
                (int) ($bucket[$measure] ?? 0),
                $direction === 'sales' ? 'ventas' : 'compras',
                $periodFilter,
                sprintf('Confirmado por naturaleza IVA: %s. No se infiere del código de tarifa.', $label),
                requiresSignoff: true,
            );

            if (($ivaNature['complete'] ?? false) !== true) {
                $pendingItems = (int) ($ivaNature['pending'] ?? 0);
                $line['incomplete'] = true;
                $line['note'] = sprintf(
                    '%s Clasificación parcial: %d %s aún sin naturaleza IVA confirmada.',
                    (string) $line['note'],
                    $pendingItems,
                    $pendingItems === 1 ? 'ítem' : 'ítems',
                );
            }

            return $line;
        }

        if (($ivaNature['complete'] ?? false) === true) {
            return $this->amount(
                $base,
                0,
                $direction === 'sales' ? 'ventas' : 'compras',
                $periodFilter,
                sprintf('Período completamente clasificado: no hay líneas de %s.', $label),
                requiresSignoff: true,
            );
        }

        return $this->unavailable($base, sprintf(
            'Requiere confirmar la naturaleza IVA por línea para %s; el código de tarifa no la determina (F5-09c).',
            $label,
        ));
    }

    /**
     * @param  array<string, mixed>  $ivaNature
     * @param  list<string>  $natures
     */
    private function natureSum(array $ivaNature, string $direction, array $natures, string $measure): ?int
    {
        $buckets = is_array($ivaNature[$direction] ?? null) ? $ivaNature[$direction] : [];
        $sum = 0;
        $found = false;

        foreach ($natures as $nature) {
            if (is_array($buckets[$nature] ?? null)) {
                $sum += (int) ($buckets[$nature][$measure] ?? 0);
                $found = true;
            }
        }

        return $found ? $sum : null;
    }

    /**
     * IVA por dirección y tarifa según `sri_percentage_code`.
     *
     * @param  list<array<string, mixed>>  $aggregates
     * @param  bool  $separateFive  El ruleset tiene casilleros propios para el 5 %
     * @return array{
     *     zero: array{base_cents: int, tax_cents: int},
     *     five: array{base_cents: int, tax_cents: int},
     *     general: array{base_cents: int, tax_cents: int},
     *     no_object: array{base_cents: int, tax_cents: int},
     *     exempt: array{base_cents: int, tax_cents: int},
     *     total_tax_cents: int,
     * }
     */
    private function iva(array $aggregates, string $direction, bool $separateFive): array
    {
        $result = [
            'zero' => ['base_cents' => 0, 'tax_cents' => 0],
            'five' => ['base_cents' => 0, 'tax_cents' => 0],
            'general' => ['base_cents' => 0, 'tax_cents' => 0],
            'no_object' => ['base_cents' => 0, 'tax_cents' => 0],
            'exempt' => ['base_cents' => 0, 'tax_cents' => 0],
            'total_tax_cents' => 0,
        ];

        foreach ($aggregates as $row) {
            if (($row['iva_nature'] ?? '') !== '') {
                continue;
            }

            if ($row['tax_code'] !== self::IVA_TAX_CODE || $row['direction'] !== $direction) {
                continue;
            }

            $bucket = match (true) {
                in_array($row['sri_percentage_code'], self::ZERO_PERCENTAGE_CODES, true) => 'zero',
                $row['sri_percentage_code'] === self::PERCENTAGE_FIVE && $separateFive => 'five',
                $row['sri_percentage_code'] === self::NOT_OBJECT_PERCENTAGE_CODE => 'no_object',
                $row['sri_percentage_code'] === self::EXEMPT_PERCENTAGE_CODE => 'exempt',
                default => 'general',
            };

            $result[$bucket]['base_cents'] += $row['base_cents'];
            $result[$bucket]['tax_cents'] += $row['tax_cents'];
            $result['total_tax_cents'] += $row['tax_cents'];
        }

        return $result;
    }

    /**
     * Retenciones practicadas por la empresa (comprobantes de retención
     * emitidos): IVA e IR, y el IVA desglosado por tarifa (721-731).
     *
     * @param  list<array<string, mixed>>  $aggregates
     * @return array{iva_received: int, iva_issued: int, ir_received: int, ir_issued: int, by_rate: array<string, int>}
     */
    private function withholdings(array $aggregates): array
    {
        $result = [
            'iva_received' => 0,
            'iva_issued' => 0,
            'ir_received' => 0,
            'ir_issued' => 0,
            'by_rate' => [],
        ];

        foreach ($aggregates as $row) {
            if (($row['iva_nature'] ?? '') !== '') {
                continue;
            }

            if ($row['document_type'] !== SriDocumentType::Withholding->value) {
                continue;
            }

            $code = (string) $row['tax_code'];
            $amount = (int) $row['retention_cents'];
            $field = $this->retentionFormField($code, (string) $row['rate']);

            if ($row['direction'] === 'purchases') {
                if ($field !== null) {
                    $result['iva_issued'] += $amount;
                    $result['by_rate'][$field] = ($result['by_rate'][$field] ?? 0) + $amount;
                } else {
                    $result['ir_issued'] += $amount;
                }
            } elseif ($field !== null) {
                $result['iva_received'] += $amount;
            } else {
                $result['ir_received'] += $amount;
            }
        }

        return $result;
    }

    /**
     * Casillero del 104 (721-731) de una retención de IVA a partir del código
     * de la línea ATS y de la tarifa.
     *
     * El comprobante de retención trae el código de la tabla ATS (1, 2, 3…)
     * y no el casillero del formulario; el porcentaje efectivo (10, 20, 30,
     * 50, 70 o 100 %) es el que identifica el casillero. También se acepta el
     * propio casillero cuando el agregado ya lo trae (721/723/…/731).
     */
    private function retentionFormField(string $code, string $rate): ?string
    {
        $boxesByRate = [
            '10' => '721',
            '20' => '723',
            '30' => '725',
            '50' => '727',
            '70' => '729',
            '100' => '731',
        ];

        if (isset($boxesByRate[$code])) {
            return $boxesByRate[$code];
        }

        // El agregado puede traer ya el casillero del 104 (721, 723, 725…).
        if (in_array($code, ['721', '723', '725', '727', '729', '731'], true)) {
            return $code;
        }

        $numericRate = rtrim(rtrim(number_format((float) $rate, 4, '.', ''), '0'), '.');

        if (isset($boxesByRate[$numericRate])) {
            return $boxesByRate[$numericRate];
        }

        return null;
    }

    /**
     * Períodos anteriores que podrían aportar crédito tributario.
     *
     * @return list<array{year: int, month: int, status: string|null, complete: bool}>
     */
    private function previousPeriods(Company $company, int $year, int $month, PeriodKind $kind): array
    {
        /** @var list<array{year: int, month: int, status: string|null, complete: bool}> $periods */
        $periods = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('period_kind', $kind->value)
            ->where(static function ($query) use ($year, $month): void {
                $query->where('year', '<', $year)
                    ->orWhere(static function ($nested) use ($year, $month): void {
                        $nested->where('year', $year)->where('month', '<', $month);
                    });
            })
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->limit(3)
            ->get(['year', 'month', 'status', 'locked_at'])
            ->map(static fn (FiscalPeriod $period): array => [
                'year' => (int) $period->year,
                'month' => (int) $period->month,
                'status' => $period->status,
                'complete' => $period->locked_at !== null,
            ])
            ->values()
            ->all();

        return $periods;
    }

    /**
     * Hallazgos abiertos que bloquean el cierre de la declaración.
     *
     * @return list<array{code: string, label: string, severity: string, total: int}>
     */
    private function findings(Company $company, Carbon $start, Carbon $end): array
    {
        $blocking = [
            FiscalRiskCode::TotalsMismatch->value,
            FiscalRiskCode::InvalidRuc->value,
            FiscalRiskCode::GhostCompany->value,
            FiscalRiskCode::DuplicateSequential->value,
        ];

        $documentIds = FiscalDocument::query()
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->select('id');

        $rows = FiscalFinding::query()
            ->where('company_id', $company->id)
            ->where('status', FiscalRiskStatus::Open->value)
            ->whereIn('code', $blocking)
            ->where('source_type', 'fiscal_document')
            ->whereIn('source_id', $documentIds)
            ->selectRaw('code, severity, COUNT(*) AS aggregate')
            ->groupBy('code', 'severity')
            ->get();

        /** @var list<array{code: string, label: string, severity: string, total: int}> $list */
        $list = $rows->map(static function (FiscalFinding $row): array {
            $code = $row->code instanceof FiscalRiskCode ? $row->code : FiscalRiskCode::tryFrom((string) $row->code);
            $severity = $row->severity;

            return [
                'code' => $code instanceof FiscalRiskCode ? $code->value : (string) $row->code,
                'label' => $code instanceof FiscalRiskCode ? $code->name : (string) $row->code,
                'severity' => $severity instanceof \BackedEnum ? (string) $severity->value : (string) $severity,
                'total' => (int) $row->getAttribute('aggregate'),
            ];
        })->values()->all();

        return $list;
    }
}
