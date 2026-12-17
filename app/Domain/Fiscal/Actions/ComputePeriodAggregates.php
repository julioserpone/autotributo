<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\Fiscal\Models\TaxRate;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Recalcula los agregados materializados de un período fiscal.
 *
 * La operación es idempotente: borra los agregados previos del período y los
 * regenera a partir de los comprobantes persistidos. Se puede invocar
 * múltiples veces sin duplicar filas.
 *
 * F5-07: el resultado se persiste en `fiscal_periods.aggregation_*`. Antes un
 * fallo revertía la transacción y el `catch` de `FinalizeSriRun` solo lo
 * reportaba, así que un período sin agregados era indistinguible de un período
 * sin comprobantes.
 */
final readonly class ComputePeriodAggregates
{
    private const IVA_TAX_CODE = '2';

    /**
     * Códigos de porcentaje del IVA que el catálogo debe conocer. Si un
     * comprobante trae otro, se conserva su tarifa pero queda un aviso: una
     * tarifa desconocida es una cifra fiscal sin respaldo normativo.
     *
     * F5-07 (Directiva del contador 2026-12-09): la tarifa de cada línea se
     * resuelve con el catálogo vigente en la **fecha de emisión** del
     * comprobante; un cambio de tarifa intra-período no mueve la base de un
     * documento y la tarifa impresa en el XML no manda sobre el catálogo.
     */
    public function handle(
        Company $company,
        int $year,
        int $month,
        PeriodKind|string $kind = PeriodKind::Monthly,
    ): FiscalPeriod {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException(sprintf('Mes inválido: %d. Debe estar entre 1 y 12.', $month));
        }

        $tenant = Tenant::query()->findOrFail($company->tenant_id);

        app(TenantContext::class)->initialize($tenant);

        $kind = $kind instanceof PeriodKind ? $kind : PeriodKind::fromValue($kind);
        $month = $kind->startMonth($month);

        $period = FiscalPeriod::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'year' => $year,
                'month' => $month,
                'period_kind' => $kind->value,
            ],
            [
                'tenant_id' => $company->tenant_id,
                'status' => 'open',
                'opened_at' => now(),
                'aggregation_status' => FiscalPeriod::AGGREGATION_PENDING,
            ],
        );

        try {
            DB::transaction(fn (): int => $this->rebuild($company, $period));
        } catch (Throwable $exception) {
            $period->markAggregationFailed($exception->getMessage());

            Log::error('fiscal.aggregation_failed', [
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'period' => sprintf('%04d-%02d-%s', $year, $month, $kind->value),
                'reason' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $period->markAggregated();

        return $period->refresh();
    }

    /**
     * Ejecuta el recálculo sin propagar la excepción.
     *
     * Se usa desde la sincronización del SRI, donde un fallo de agregación no
     * debe cambiar el veredicto del run; el motivo queda en el período
     * (`aggregation_status = failed` + `aggregation_error`) y en el log.
     *
     * @return bool si la agregación terminó bien
     */
    public function attempt(
        Company $company,
        int $year,
        int $month,
        PeriodKind|string $kind = PeriodKind::Monthly,
    ): bool {
        try {
            $this->handle($company, $year, $month, $kind);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Borra y regenera los agregados del período dentro de una transacción.
     *
     * El rango sale de la periodicidad del período (`FiscalPeriod::startsAt`
     * y `endsAt`), no de `year`/`month`: un semestre agrega enero-junio o
     * julio-diciembre de una sola pasada, sin sumar los agregados mensuales
     * (sumar meses duplicaría las notas de crédito entre períodos).
     *
     * @return int número de filas escritas
     */
    private function rebuild(Company $company, FiscalPeriod $period): int
    {
        PeriodAggregate::query()
            ->where('fiscal_period_id', $period->id)
            ->delete();

        $start = $period->startsAt();
        $end = $period->endsAt();

        $documents = FiscalDocument::query()
            ->with(['taxes', 'retentions', 'payments', 'items.taxes'])
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->get();

        /**
         * Tarifa por código de porcentaje del SRI, vigente en la **fecha de
         * emisión** de cada comprobante (ADR-0005 regla 5). La factura no
         * publica `<tarifa>` en `totalImpuesto` (solo en el detalle), así que
         * el impuesto de cabecera llega con tarifa 0 y se resuelve contra el
         * catálogo histórico por comprobante, no contra el fin del período:
         * un cambio intra-período no puede mover la base de un documento.
         */
        $ratesByDate = [];
        $ratesForDate = function (string $issueDate) use (&$ratesByDate): array {
            if (isset($ratesByDate[$issueDate])) {
                return $ratesByDate[$issueDate];
            }

            $rates = TaxRate::query()
                ->where('code', 'IVA')
                ->where('valid_from', '<=', $issueDate)
                ->where(function ($query) use ($issueDate): void {
                    $query->whereNull('valid_to')
                        ->orWhere('valid_to', '>=', $issueDate);
                })
                ->orderByDesc('valid_from')
                ->get();

            return $ratesByDate[$issueDate] = $this->ratesByPercentageCode($rates);
        };

        /** @var array<string, array<string, mixed>> $buckets */
        $buckets = [];
        /** @var array<string, true> $unknownCodes */
        $unknownCodes = [];

        foreach ($documents as $document) {
            $direction = $document->document_type->tradeDirection($document->direction);
            $paymentType = $this->paymentType($document, $direction);
            $ratesByPercentageCode = $ratesForDate($document->issue_date->toDateString());

            foreach ($document->taxes as $tax) {
                [$rate, $known] = $this->effectiveRate(
                    (string) $tax->rate,
                    (string) $tax->sri_percentage_code,
                    $ratesByPercentageCode,
                );

                if (! $known) {
                    $unknownCodes[(string) $tax->sri_percentage_code] = true;
                }

                $key = implode('|', [
                    $direction,
                    $document->document_type->value,
                    $paymentType,
                    $tax->tax_code,
                    $tax->sri_percentage_code,
                    $rate,
                ]);

                if (! isset($buckets[$key])) {
                    $buckets[$key] = [
                        'direction' => $direction,
                        'iva_nature' => '',
                        'document_type' => $document->document_type->value,
                        'payment_type' => $paymentType,
                        'tax_code' => $tax->tax_code,
                        'sri_percentage_code' => $tax->sri_percentage_code,
                        'rate' => $rate,
                        'base_cents' => 0,
                        'tax_cents' => 0,
                        'retention_cents' => 0,
                        'documents' => [],
                    ];
                }

                $buckets[$key]['base_cents'] += $tax->base_cents;
                $buckets[$key]['tax_cents'] += $tax->amount_cents;
                $buckets[$key]['documents'][$document->id] = true;
            }

            foreach ($document->retentions as $retention) {
                if ($retention->retention_code === null) {
                    continue;
                }

                $key = implode('|', [
                    $direction,
                    $document->document_type->value,
                    'unspecified',
                    $retention->retention_code,
                    '',
                    (string) $retention->rate,
                ]);

                if (! isset($buckets[$key])) {
                    $buckets[$key] = [
                        'direction' => $direction,
                        'iva_nature' => '',
                        'document_type' => $document->document_type->value,
                        'payment_type' => 'unspecified',
                        'tax_code' => $retention->retention_code,
                        'sri_percentage_code' => '',
                        'rate' => $retention->rate,
                        'base_cents' => 0,
                        'tax_cents' => 0,
                        'retention_cents' => 0,
                        'documents' => [],
                    ];
                }

                $buckets[$key]['base_cents'] += $retention->base_cents;
                $buckets[$key]['retention_cents'] += $retention->amount_cents;
                $buckets[$key]['documents'][$document->id] = true;
            }

            // F5-09c: agregados por naturaleza IVA confirmada, desde los
            // impuestos de cada línea (no de la cabecera). Las filas de
            // cabecera llevan `iva_nature = ''` y no se mezclan con estas.
            foreach ($document->items as $item) {
                if (! $item->hasConfirmedIvaNature()) {
                    continue;
                }

                $nature = (string) $item->iva_nature;
                $itemTaxes = $item->taxes
                    ->filter(static fn ($itemTax): bool => (string) $itemTax->tax_code === self::IVA_TAX_CODE)
                    ->values();

                if ($itemTaxes->isEmpty()) {
                    $itemTaxes = collect([(object) [
                        'sri_percentage_code' => '',
                        'rate' => '0',
                        'base_cents' => (int) $item->subtotal_cents,
                        'amount_cents' => 0,
                    ]]);
                }

                foreach ($itemTaxes as $tax) {
                    [$rate, $known] = $this->effectiveRate(
                        (string) $tax->rate,
                        (string) $tax->sri_percentage_code,
                        $ratesByPercentageCode,
                    );

                    if (! $known) {
                        $unknownCodes[(string) $tax->sri_percentage_code] = true;
                    }

                    $key = implode('|', [
                        'nature',
                        $direction,
                        $document->document_type->value,
                        $paymentType,
                        (string) $tax->sri_percentage_code,
                        $rate,
                        $nature,
                    ]);

                    if (! isset($buckets[$key])) {
                        $buckets[$key] = [
                            'direction' => $direction,
                            'iva_nature' => $nature,
                            'document_type' => $document->document_type->value,
                            'payment_type' => $paymentType,
                            'tax_code' => self::IVA_TAX_CODE,
                            'sri_percentage_code' => (string) $tax->sri_percentage_code,
                            'rate' => $rate,
                            'base_cents' => 0,
                            'tax_cents' => 0,
                            'retention_cents' => 0,
                            'documents' => [],
                        ];
                    }

                    $buckets[$key]['base_cents'] += (int) $tax->base_cents;
                    $buckets[$key]['tax_cents'] += (int) $tax->amount_cents;
                    $buckets[$key]['documents'][$document->id] = true;
                }
            }
        }

        if ($unknownCodes !== []) {
            Log::warning('fiscal.unknown_percentage_codes', [
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'period' => sprintf('%04d-%02d-%s', $period->year, $period->month, $period->kind()->value),
                'codes' => array_keys($unknownCodes),
            ]);
        }

        $now = now();

        foreach ($buckets as $bucket) {
            PeriodAggregate::query()->create([
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'fiscal_period_id' => $period->id,
                'direction' => $bucket['direction'],
                'iva_nature' => $bucket['iva_nature'],
                'document_type' => $bucket['document_type'],
                'payment_type' => $bucket['payment_type'],
                'tax_code' => $bucket['tax_code'],
                'sri_percentage_code' => $bucket['sri_percentage_code'],
                'rate' => $bucket['rate'],
                'base_cents' => $bucket['base_cents'],
                'tax_cents' => $bucket['tax_cents'],
                'retention_cents' => $bucket['retention_cents'],
                'documents_count' => count($bucket['documents']),
                'computed_at' => $now,
                'version' => 1,
            ]);
        }

        return count($buckets);
    }

    /**
     * Tipo de pago de la operación para la dimensión de los agregados.
     *
     * Solo las ventas pueden separarse: las compras y los documentos que no
     * son factura (notas de crédito/débito) no traen formas de pago útiles
     * para el 104. Una factura sin `<pagos>` queda como `unspecified` —no se
     * asume contado— y una factura pagada en parte al contado y en parte a
     * crédito también, porque el agregado no puede repartir el impuesto.
     */
    private function paymentType(FiscalDocument $document, string $direction): string
    {
        if ($direction !== 'sales') {
            return 'unspecified';
        }

        $credit = false;
        $cash = false;

        foreach ($document->payments as $payment) {
            if ($payment->term_days > 0) {
                $credit = true;
            } else {
                $cash = true;
            }
        }

        if ($credit && $cash) {
            return 'mixed';
        }

        if ($credit) {
            return 'credit';
        }

        return $cash ? 'cash' : 'unspecified';
    }

    /**
     * Tarifa vigente por `codigoPorcentaje`, sin repetir códigos.
     *
     * La consulta viene ordenada por `valid_from` descendente, así que la
     * primera fila de cada código es la vigente al fin del período.
     *
     * @param  Collection<int, TaxRate>  $rates
     * @return array<string, string>
     */
    private function ratesByPercentageCode($rates): array
    {
        $map = [];

        foreach ($rates as $rate) {
            $code = (string) $rate->sri_percentage_code;

            if (! isset($map[$code])) {
                $map[$code] = (string) $rate->rate;
            }
        }

        return $map;
    }

    /**
     * Tarifa efectiva del impuesto: la que resuelve el catálogo para el
     * `codigoPorcentaje` en la fecha de emisión. El catálogo es la fuente:
     * una tarifa impresa en el XML que lo contradiga (p. ej. 12 % con código
     * 4 en 2026) queda marcada como código desconocido para revisión, en lugar
     * de entrar al agregado sin respaldo normativo.
     *
     * Devuelve también si el código se resolvió con el catálogo. La tarifa se
     * conserva como cadena decimal: nunca se convierte a `float` en la ruta de
     * dinero (ADR-0002).
     *
     * @param  array<string, string>  $ratesByPercentageCode
     * @return array{0: string, 1: bool}
     */
    private function effectiveRate(string $documentRate, string $percentageCode, array $ratesByPercentageCode): array
    {
        $catalogRate = $ratesByPercentageCode[$percentageCode] ?? null;

        if ($catalogRate !== null) {
            return [$catalogRate, true];
        }

        if ((float) $documentRate > 0.0) {
            return [$documentRate, false];
        }

        // Tarifa 0 declarada por el comprobante: es un valor legítimo, no un
        // código desconocido (p. ej. `codigoPorcentaje = 0`).
        if (trim($percentageCode) === '0') {
            return [$documentRate, true];
        }

        return [$documentRate, false];
    }
}
