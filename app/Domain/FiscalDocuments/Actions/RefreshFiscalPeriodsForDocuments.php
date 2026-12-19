<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ComputePeriodAggregates;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\FiscalDocuments\Models\FiscalDocument;

/**
 * Recalcula los agregados de los períodos existentes que cubren uno o varios
 * comprobantes, sin crear períodos nuevos desde una captura de línea.
 */
final readonly class RefreshFiscalPeriodsForDocuments
{
    public function __construct(private ComputePeriodAggregates $compute) {}

    /**
     * @param  iterable<int, FiscalDocument>  $documents
     */
    public function handle(iterable $documents): void
    {
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var array<int, Company> $companies */
        $companies = [];

        foreach ($documents as $document) {
            $company = $companies[$document->company_id]
                ?? Company::query()->find($document->company_id);

            if (! $company instanceof Company) {
                continue;
            }

            $companies[$document->company_id] = $company;
            $date = $document->issue_date->toDateString();

            $periods = FiscalPeriod::query()
                ->where('company_id', $company->id)
                ->get()
                ->filter(static fn (FiscalPeriod $period): bool => $period->containsDate($date));

            foreach ($periods as $period) {
                $key = sprintf(
                    '%d:%d:%d:%s',
                    $company->id,
                    (int) $period->year,
                    (int) $period->month,
                    $period->kind()->value,
                );

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;

                $this->compute->attempt(
                    $company,
                    (int) $period->year,
                    (int) $period->month,
                    $period->kind(),
                );
            }
        }
    }
}
