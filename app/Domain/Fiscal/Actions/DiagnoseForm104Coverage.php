<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form104Coverage;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;

/**
 * Arma el diagnóstico de cobertura por casillero del Formulario 104 (F5-09h).
 *
 * Reutiliza `BuildForm104Draft` como única fuente de las reglas de cálculo y
 * clasifica sus líneas sin volver a inferir valores fiscales. El reporte no
 * contiene PII: solo identificadores públicos, contadores y códigos.
 */
final readonly class DiagnoseForm104Coverage
{
    private const STATUS_CALCULATED = 'calculated';

    private const STATUS_PROVISIONAL = 'provisional';

    private const STATUS_MANUAL = 'manual';

    private const STATUS_NO_SOURCE = 'no_source';

    private const STATUS_NOT_APPLICABLE = 'not_applicable';

    /** Casilleros que dependen de la naturaleza IVA por ítem (F5-09c). */
    private const IVA_NATURE_FIELDS = [
        '402', '403', '404', '405', '406', '407', '408', '431',
        '500', '501', '502', '507', '508', '520', '521', '522', '531', '532',
    ];

    /** Casilleros que arrastran saldo de la declaración cerrada anterior. */
    private const CARRY_FORWARD_FIELDS = ['483', '605', '606', '607', '608'];

    public function __construct(
        private BuildForm104Draft $draft,
    ) {}

    public function handle(
        Company $company,
        int $year,
        int $month,
        PeriodKind|string|null $kind = PeriodKind::Monthly,
    ): Form104Coverage {
        $kind = $kind instanceof PeriodKind ? $kind : PeriodKind::fromValue((string) $kind);
        $draft = $this->draft->handle($company, $year, $month, $kind);

        return $this->fromDraft($company, $draft->toArray(), null);
    }

    /**
     * Cobertura de una declaración persistida concreta.
     *
     * La foto guardada se clasifica tal como se declaró y se compara contra el
     * borrador actual del mismo período, sin modificar la declaración.
     */
    public function forDeclaration(Company $company, TaxDeclaration $declaration): Form104Coverage
    {
        $kind = $declaration->kind();
        $current = $this->draft->handle(
            $company,
            (int) $declaration->year,
            (int) $declaration->month,
            $kind,
        );

        $coverage = $this->fromDraft(
            $company,
            is_array($declaration->payload) ? $declaration->payload : [],
            [
                'id' => (int) $declaration->id,
                'version' => (int) $declaration->version,
                'status' => $declaration->status->value,
                'status_label' => $declaration->status->label(),
                'checksum' => $declaration->checksum,
            ],
        );

        $comparison = $this->compare($coverage, $this->fromDraft($company, $current->toArray(), null));

        return new Form104Coverage(
            source: 'declaration',
            company: $coverage->company,
            period: $coverage->period,
            declaration: $coverage->declaration,
            summary: $coverage->summary,
            lines: $coverage->lines,
            documents: $coverage->documents,
            rates: $coverage->rates,
            reconciliation: $coverage->reconciliation,
            gaps: $coverage->gaps,
            closure: $coverage->closure,
            comparison: $comparison,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $declaration
     */
    private function fromDraft(Company $company, array $payload, ?array $declaration): Form104Coverage
    {
        /** @var array<string, mixed> $period */
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        /** @var list<array<string, mixed>> $rawLines */
        $rawLines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        /** @var array<string, mixed> $ivaNature */
        $ivaNature = is_array($payload['iva_nature'] ?? null) ? $payload['iva_nature'] : [];
        /** @var array<string, mixed> $profile */
        $profile = is_array($payload['profile'] ?? null) ? $payload['profile'] : [];
        /** @var array<string, mixed> $carryForward */
        $carryForward = is_array($payload['carry_forward'] ?? null) ? $payload['carry_forward'] : [];
        /** @var list<array<string, mixed>> $validationFindings */
        $validationFindings = is_array($payload['validation_findings'] ?? null)
            ? $payload['validation_findings']
            : [];

        $ivaPending = (int) ($ivaNature['pending'] ?? 0);
        $carryPending = ($carryForward['status'] ?? null) === 'pending';
        $natureIncomplete = ($ivaNature['complete'] ?? true) === false;

        $lines = [];
        $counts = [
            self::STATUS_CALCULATED => 0,
            self::STATUS_PROVISIONAL => 0,
            self::STATUS_MANUAL => 0,
            self::STATUS_NO_SOURCE => 0,
            self::STATUS_NOT_APPLICABLE => 0,
        ];
        $missing = [];
        $overridden = 0;

        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $field = (string) ($line['field'] ?? '');

            if (empty($line['visible']) || $field === '' || $line['line_code'] === null) {
                continue;
            }

            $classification = $this->classify(
                $line,
                $field,
                $ivaPending,
                $carryPending,
                $natureIncomplete,
            );

            $counts[$classification['status']]++;

            if ($classification['status'] === self::STATUS_MANUAL && ($line['overridden'] ?? false) === true) {
                $overridden++;
            }

            foreach ($classification['missing'] as $code) {
                $missing[$code] = ($missing[$code] ?? 0) + 1;
            }

            $lines[] = [
                'field' => $field,
                'label' => (string) ($line['label'] ?? ''),
                'section' => (string) ($line['section'] ?? ''),
                'group' => (string) ($line['group'] ?? ''),
                'block' => (string) ($line['block'] ?? ''),
                'status' => $classification['status'],
                'status_label' => $this->statusLabel($classification['status']),
                'value_cents' => is_int($line['value_cents'] ?? null) ? (int) $line['value_cents'] : null,
                'requires_signoff' => ($line['requires_signoff'] ?? false) === true,
                'overridden' => ($line['overridden'] ?? false) === true,
                'incomplete' => ($line['incomplete'] ?? false) === true,
                'missing' => $classification['missing'],
                'note' => is_string($line['note'] ?? null) ? $line['note'] : null,
            ];
        }

        $itemsPendingClassification = $this->pendingClassificationItems($company, $period);
        $documents = [
            'issued' => (int) $this->lineValue($rawLines, '111'),
            'issued_cancelled' => (int) $this->lineValue($rawLines, '113'),
            'received' => (int) $this->lineValue($rawLines, '115'),
            'received_cancelled' => (int) $this->lineValue($rawLines, '117'),
            'withholdings_received' => (int) $this->lineValue($rawLines, '119'),
            'items_total' => (int) ($ivaNature['items_total'] ?? 0),
            'items_iva_nature_confirmed' => (int) ($ivaNature['confirmed'] ?? 0),
            'items_iva_nature_pending' => $ivaPending,
            'items_classification_pending' => $itemsPendingClassification,
        ];

        $rates = $this->rates($company, $period);
        $gaps = $this->gaps($missing);

        $closure = [
            'ready' => false,
            'blockers' => [],
        ];

        $hasPeriod = ($period['has_period'] ?? false) === true;
        $aggregation = (string) ($period['aggregation_status'] ?? 'pending');

        if (! $hasPeriod) {
            $closure['blockers'][] = 'period_missing';
        } elseif ($aggregation !== 'completed') {
            $closure['blockers'][] = 'aggregation_not_completed';
        }

        if ($natureIncomplete || $ivaPending > 0) {
            $closure['blockers'][] = 'iva_nature_pending';
        }

        if ($itemsPendingClassification > 0) {
            $closure['blockers'][] = 'classification_pending';
        }

        if ($carryPending) {
            $closure['blockers'][] = 'carry_forward_missing';
        }

        if (($profile['confirmed'] ?? false) !== true) {
            $closure['blockers'][] = 'profile_not_confirmed';
        }

        $validationErrors = array_values(array_filter(
            $validationFindings,
            static fn (mixed $finding): bool => is_array($finding) && ($finding['severity'] ?? null) === 'error',
        ));

        if ($validationErrors !== []) {
            $closure['blockers'][] = 'validation_errors';
        }

        if ($counts[self::STATUS_NO_SOURCE] > 0) {
            $closure['blockers'][] = 'lines_without_source';
        }

        if ($counts[self::STATUS_PROVISIONAL] > 0) {
            $closure['blockers'][] = 'provisional_lines';
        }

        if (($ivaNature['reconciliation']['balanced'] ?? null) === false) {
            $closure['blockers'][] = 'iva_nature_reconciliation_mismatch';
        }

        $closure['ready'] = $closure['blockers'] === [];

        $totalLines = array_sum($counts);

        return new Form104Coverage(
            source: $declaration === null ? 'draft' : 'declaration',
            company: ['public_id' => $company->public_id],
            period: [
                'year' => (int) ($period['year'] ?? 0),
                'month' => (int) ($period['month'] ?? 0),
                'period_kind' => (string) ($period['period_kind'] ?? ''),
                'period_label' => (string) ($period['period_label'] ?? ''),
                'from' => (string) ($period['from'] ?? ''),
                'to' => (string) ($period['to'] ?? ''),
                'ruleset' => (string) ($period['ruleset'] ?? ''),
                'has_period' => $hasPeriod,
                'status' => $period['status'] ?? null,
                'aggregation_status' => $aggregation,
                'aggregation_error' => is_string($period['aggregation_error'] ?? null)
                    ? $period['aggregation_error']
                    : null,
            ],
            declaration: $declaration,
            summary: [
                'total_lines' => $totalLines,
                'calculated' => $counts[self::STATUS_CALCULATED],
                'provisional' => $counts[self::STATUS_PROVISIONAL],
                'manual' => $counts[self::STATUS_MANUAL],
                'no_source' => $counts[self::STATUS_NO_SOURCE],
                'not_applicable' => $counts[self::STATUS_NOT_APPLICABLE],
                'overridden' => $overridden,
                'coverage_percent' => $totalLines === 0
                    ? 0
                    : (int) round(
                        (($counts[self::STATUS_CALCULATED] + $counts[self::STATUS_MANUAL] + $counts[self::STATUS_NOT_APPLICABLE]) / $totalLines) * 100,
                    ),
            ],
            lines: $lines,
            documents: $documents,
            rates: $rates,
            reconciliation: [
                'iva_nature' => is_array($ivaNature['reconciliation'] ?? null)
                    ? $ivaNature['reconciliation']
                    : ['balanced' => null],
                'pending_base_cents' => is_array($ivaNature['pending_base_cents'] ?? null)
                    ? $ivaNature['pending_base_cents']
                    : ['sales' => 0, 'purchases' => 0],
                'validation_findings' => $validationFindings,
            ],
            gaps: $gaps,
            closure: $closure,
            comparison: null,
        );
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{status: string, missing: list<string>}
     */
    private function classify(
        array $line,
        string $field,
        int $ivaPending,
        bool $carryPending,
        bool $natureIncomplete,
    ): array {
        if (($line['overridden'] ?? false) === true) {
            return ['status' => self::STATUS_MANUAL, 'missing' => []];
        }

        $appliesTo = (string) ($line['applies_to'] ?? '');

        if ($appliesTo === 'not_applicable') {
            return ['status' => self::STATUS_NOT_APPLICABLE, 'missing' => []];
        }

        if (($line['manual'] ?? false) === true || $appliesTo === 'manual') {
            return ['status' => self::STATUS_MANUAL, 'missing' => ['manual_capture']];
        }

        if (($line['unavailable'] ?? false) === true) {
            $missing = ['source_missing'];
            $note = is_string($line['note'] ?? null) ? $line['note'] : '';

            if ($ivaPending > 0 && in_array($field, self::IVA_NATURE_FIELDS, true)) {
                $missing = ['iva_nature_pending'];
            } elseif ($carryPending && in_array($field, self::CARRY_FORWARD_FIELDS, true)) {
                $missing = ['carry_forward_missing'];
            } elseif (in_array($field, ['480', '481'], true) && str_contains($note, 'sin dato de pago')) {
                $missing = ['payment_type_missing'];
            }

            return ['status' => self::STATUS_NO_SOURCE, 'missing' => $missing];
        }

        $missing = [];

        if (($line['requires_signoff'] ?? false) === true) {
            $missing[] = 'signoff_required';
        }

        if (($line['incomplete'] ?? false) === true && ($natureIncomplete || $ivaPending > 0)) {
            $missing[] = 'iva_nature_pending';
        }

        if ($missing !== []) {
            return ['status' => self::STATUS_PROVISIONAL, 'missing' => array_values(array_unique($missing))];
        }

        return ['status' => self::STATUS_CALCULATED, 'missing' => []];
    }

    /**
     * @param  array<string, mixed>  $period
     */
    private function pendingClassificationItems(Company $company, array $period): int
    {
        $from = is_string($period['from'] ?? null) ? $period['from'] : null;
        $to = is_string($period['to'] ?? null) ? $period['to'] : null;

        if ($from === null || $to === null || $from === '' || $to === '') {
            return 0;
        }

        return FiscalDocumentItem::query()
            ->where('classification_status', FiscalDocumentItem::STATUS_PENDING)
            ->whereHas('fiscal_document', static function ($query) use ($company, $from, $to): void {
                $query->where('company_id', $company->id)
                    ->whereBetween('issue_date', [$from, $to]);
            })
            ->count();
    }

    /**
     * @param  array<string, mixed>  $period
     * @return list<array<string, mixed>>
     */
    private function rates(Company $company, array $period): array
    {
        $year = (int) ($period['year'] ?? 0);
        $month = (int) ($period['month'] ?? 0);
        $kind = (string) ($period['period_kind'] ?? '');

        if ($year === 0 || $month === 0 || $kind === '') {
            return [];
        }

        $fiscalPeriod = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind)
            ->first();

        if (! $fiscalPeriod instanceof FiscalPeriod) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = PeriodAggregate::query()
            ->where('fiscal_period_id', $fiscalPeriod->id)
            ->orderBy('direction')
            ->orderBy('sri_percentage_code')
            ->orderBy('rate')
            ->get()
            ->map(static fn (PeriodAggregate $row): array => [
                'direction' => (string) $row->direction,
                'document_type' => (string) $row->document_type,
                'sri_percentage_code' => (string) $row->sri_percentage_code,
                'rate' => (string) $row->rate,
                'iva_nature' => (string) ($row->iva_nature ?? ''),
                'payment_type' => (string) ($row->payment_type ?? 'unspecified'),
                'base_cents' => (int) $row->base_cents,
                'tax_cents' => (int) $row->tax_cents,
                'retention_cents' => (int) $row->retention_cents,
                'documents_count' => (int) $row->documents_count,
            ])
            ->values()
            ->all();

        return array_values($rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rawLines
     */
    private function lineValue(array $rawLines, string $field): ?int
    {
        foreach ($rawLines as $line) {
            if (($line['field'] ?? null) === $field && is_int($line['value_cents'] ?? null)) {
                return (int) $line['value_cents'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, int>  $missing
     * @return list<array<string, mixed>>
     */
    private function gaps(array $missing): array
    {
        $labels = [
            'source_missing' => 'Casilleros sin fuente de datos',
            'signoff_required' => 'Casilleros provisionales que requieren firma del contador',
            'iva_nature_pending' => 'Naturaleza IVA pendiente por ítem',
            'carry_forward_missing' => 'Arrastre sin declaración cerrada anterior',
            'payment_type_missing' => 'Ventas gravadas sin forma de pago identificada',
            'manual_capture' => 'Casilleros de captura manual pendientes',
        ];

        $gaps = [];

        foreach ($missing as $code => $count) {
            $gaps[] = [
                'code' => $code,
                'label' => $labels[$code] ?? $code,
                'count' => $count,
            ];
        }

        usort($gaps, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $gaps;
    }

    /**
     * @return array{has_differences: bool, differences: list<array<string, mixed>>}
     */
    private function compare(Form104Coverage $saved, Form104Coverage $current): array
    {
        $currentByField = [];

        foreach ($current->lines as $line) {
            $currentByField[$line['field']] = $line;
        }

        $differences = [];

        foreach ($saved->lines as $line) {
            $field = (string) $line['field'];
            $other = $currentByField[$field] ?? null;
            $otherValue = is_array($other) ? $other['value_cents'] : null;
            $otherStatus = is_array($other) ? $other['status'] : null;

            if ($line['value_cents'] !== $otherValue || $line['status'] !== $otherStatus) {
                $differences[] = [
                    'field' => $field,
                    'saved_value_cents' => $line['value_cents'],
                    'current_value_cents' => $otherValue,
                    'saved_status' => $line['status'],
                    'current_status' => $otherStatus,
                ];
            }
        }

        return [
            'has_differences' => $differences !== [],
            'differences' => $differences,
        ];
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_CALCULATED => 'Calculado',
            self::STATUS_PROVISIONAL => 'Provisional',
            self::STATUS_MANUAL => 'Manual',
            self::STATUS_NO_SOURCE => 'Sin fuente',
            default => 'No aplica',
        };
    }
}
