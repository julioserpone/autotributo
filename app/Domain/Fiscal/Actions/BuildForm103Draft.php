<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form103Draft;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use Carbon\Carbon;

/**
 * Construye el borrador del Formulario 103 (F5-03).
 *
 * Consolida las retenciones practicadas por la empresa (comprobantes de
 * retención emitidos, tipo 07) agrupadas por tipo de impuesto y código de
 * retención. Solo lectura: se deriva de los comprobantes importados.
 */
final readonly class BuildForm103Draft
{
    public function handle(Company $company, int $year, int $month): Form103Draft
    {
        $start = Carbon::createFromDate($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $period = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $month)
            ->first();

        $documents = FiscalDocument::query()
            ->where('company_id', $company->id)
            ->where('document_type', '07')
            ->where('direction', FiscalDocument::DIRECTION_ISSUED)
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->with('retentions')
            ->get();

        $buckets = [];
        $unclassifiedRetentionLines = 0;

        foreach ($documents as $document) {
            foreach ($document->retentions as $line) {
                if ($line->retention_code === null) {
                    $unclassifiedRetentionLines++;

                    continue;
                }

                $key = $line->tax_type.'|'.$line->retention_code;

                if (! isset($buckets[$key])) {
                    $buckets[$key] = [
                        'tax_type' => (string) $line->tax_type,
                        'retention_code' => (string) $line->retention_code,
                        'base_cents' => 0,
                        'retained_cents' => 0,
                        'documents' => [],
                    ];
                }

                $buckets[$key]['base_cents'] += (int) $line->base_cents;
                $buckets[$key]['retained_cents'] += (int) $line->amount_cents;
                $buckets[$key]['documents'][$document->id] = true;
            }
        }

        $lines = array_values(array_map(
            static fn (array $bucket): array => [
                'tax_type' => $bucket['tax_type'],
                'retention_code' => $bucket['retention_code'],
                'base_cents' => $bucket['base_cents'],
                'retained_cents' => $bucket['retained_cents'],
                'documents_count' => count($bucket['documents']),
            ],
            $buckets,
        ));

        usort($lines, static fn (array $a, array $b): int => [$a['tax_type'], $a['retention_code']] <=> [$b['tax_type'], $b['retention_code']]);

        $aggregationStatus = $period instanceof FiscalPeriod
            ? (string) $period->aggregation_status
            : 'pending';

        return new Form103Draft(
            company: [
                'public_id' => $company->public_id,
                'legal_name' => $company->legal_name,
                'ruc' => $company->ruc,
            ],
            period: [
                'form_code' => Form103Draft::FORM_CODE,
                'year' => $year,
                'month' => $month,
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
                'has_period' => $period instanceof FiscalPeriod,
                'aggregation_status' => $aggregationStatus,
                'aggregation_error' => $period instanceof FiscalPeriod ? $period->aggregation_error : null,
                'unclassified_retention_lines' => $unclassifiedRetentionLines,
            ],
            status: [
                'draft' => true,
                'editable' => false,
                'source' => 'retention_lines',
                'requires_signoff' => true,
                'notice' => 'Borrador derivado de los comprobantes de retención importados. No es una declaración: el cierre y la presentación llegan con el ciclo de vida (F5-05) y requieren la firma del contador.',
            ],
            lines: $lines,
        );
    }
}
