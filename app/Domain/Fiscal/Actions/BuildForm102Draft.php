<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Data\Form102Draft;
use App\Domain\Fiscal\Models\PersonalExpenseCap;

/**
 * Construye el borrador del Formulario 102/101 (F5-04).
 *
 * Consolida los gastos personales deducibles del año por categoría, derivados
 * de los ítems clasificados de los comprobantes, y los compara con los topes
 * anuales (`personal_expense_caps`). Es de solo lectura derivada.
 */
final readonly class BuildForm102Draft
{
    public function handle(Company $company, int $year, int $dependents = 0): Form102Draft
    {
        $dependents = max(0, min(5, $dependents));

        $globalCap = PersonalExpenseCap::query()
            ->where('fiscal_year', $year)
            ->where('category_code', 'global')
            ->where('dependents', $dependents)
            ->first();

        $catastrophicCap = PersonalExpenseCap::query()
            ->where('fiscal_year', $year)
            ->where('category_code', 'catastrophic_illness')
            ->where('dependents', 0)
            ->first();

        $buckets = [];

        $classifications = Classification::query()
            ->whereHas('expenseCategory', static fn ($query) => $query->where('is_personal_deductible', true))
            ->with(['expenseCategory', 'fiscal_documentItem.fiscal_document'])
            ->get();

        foreach ($classifications as $classification) {
            $item = $classification->fiscal_documentItem;
            $document = $item?->fiscal_document;

            if ($document === null || (int) substr((string) $document->issue_date, 0, 4) !== $year) {
                continue;
            }

            if ((int) $document->company_id !== (int) $company->id) {
                continue;
            }

            $category = $classification->expenseCategory;

            if (! $category instanceof ExpenseCategory) {
                continue;
            }

            $key = $category->code;

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'category_code' => $category->code,
                    'category_name' => $category->name,
                    'total_cents' => 0,
                    'documents_count' => 0,
                    'document_ids' => [],
                ];
            }

            $buckets[$key]['total_cents'] += (int) ($item->total_cents ?? 0);
            $buckets[$key]['document_ids'][$document->id] = true;
        }

        foreach ($buckets as $key => $bucket) {
            $buckets[$key]['documents_count'] = count($bucket['document_ids']);
            unset($buckets[$key]['document_ids']);
        }

        $lines = array_values($buckets);
        usort($lines, static fn (array $a, array $b): int => $a['category_code'] <=> $b['category_code']);

        $totalPersonal = array_sum(array_column($lines, 'total_cents'));

        $capCents = $globalCap !== null ? $globalCap->cap_cents : 0;

        return new Form102Draft(
            company: [
                'public_id' => $company->public_id,
                'legal_name' => $company->legal_name,
                'ruc' => $company->ruc,
            ],
            period: [
                'form_code' => Form102Draft::FORM_CODE,
                'year' => $year,
                'dependents' => $dependents,
            ],
            status: [
                'draft' => true,
                'editable' => false,
                'source' => 'classifications',
                'requires_signoff' => true,
                'notice' => 'Borrador derivado de los gastos personales clasificados. No es una declaración: el cierre y la presentación llegan con el ciclo de vida (F5-05) y requieren la firma del contador.',
            ],
            lines: $lines,
            caps: [
                'global_cap_cents' => $capCents,
                'global_total_cents' => $totalPersonal,
                'excess_cents' => max(0, $totalPersonal - $capCents),
                'catastrophic_cap_cents' => $catastrophicCap !== null ? $catastrophicCap->cap_cents : 0,
                'baskets' => $globalCap?->baskets,
            ],
        );
    }
}
