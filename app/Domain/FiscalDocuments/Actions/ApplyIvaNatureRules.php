<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Support\FiscalPeriodGuard;
use App\Domain\FiscalDocuments\Data\IvaNatureApplicationResult;
use App\Domain\FiscalDocuments\Enums\IvaNatureMatchType;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Domain\FiscalDocuments\Services\IvaNatureRuleMatcher;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aplica reglas explícitas de naturaleza IVA a líneas pendientes (F5-09c).
 *
 * Nunca pisa una línea confirmada manualmente ni un período cerrado. Cada
 * línea clasificada por regla conserva `iva_nature_source = rule` y el id de
 * la regla; cada documento afectado deja auditoría con las reglas y las líneas
 * para que la decisión sea trazable y no una inferencia silenciosa.
 */
final readonly class ApplyIvaNatureRules
{
    public function __construct(
        private IvaNatureRuleMatcher $matcher,
        private FiscalPeriodGuard $guard,
        private RecordAudit $audit,
        private RefreshFiscalPeriodsForDocuments $refresh,
    ) {}

    /**
     * Aplica las reglas activas del tenant a las líneas pendientes de un
     * comprobante. Devuelve cuántas líneas quedaron confirmadas.
     */
    public function forDocument(FiscalDocument $document, bool $refresh = false): int
    {
        $company = Company::query()->find($document->company_id);

        if (! $company instanceof Company || ! $this->guard->isEditable($company, $document->issue_date)) {
            return 0;
        }

        $direction = $document->document_type->tradeDirection($document->direction);

        $rules = IvaNatureRule::query()
            ->where('direction', $direction)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($rules->isEmpty()) {
            return 0;
        }

        $pending = $document->items()
            ->where(function (Builder $query): void {
                $query->whereNull('iva_nature')
                    ->orWhere('iva_nature_status', '!=', FiscalDocumentItem::IVA_NATURE_CONFIRMED);
            })
            ->orderBy('line_number')
            ->get();

        $applied = $this->applyToItems($document, $pending, $rules, null);

        if ($applied > 0 && $refresh) {
            $this->refresh->handle([$document]);
        }

        return $applied;
    }

    /**
     * Aplica una regla concreta a todas las líneas pendientes del tenant que
     * coinciden con su patrón, respetando dirección y períodos abiertos.
     */
    public function forRule(IvaNatureRule $rule, ?User $actor = null): IvaNatureApplicationResult
    {
        if (! $rule->is_active) {
            return new IvaNatureApplicationResult;
        }

        $items = FiscalDocumentItem::query()
            ->where(function (Builder $query): void {
                $query->whereNull('iva_nature')
                    ->orWhere('iva_nature_status', '!=', FiscalDocumentItem::IVA_NATURE_CONFIRMED);
            })
            ->tap(fn (Builder $query): Builder => $this->whereMatchesRule($query, $rule))
            ->orderBy('fiscal_document_id')
            ->orderBy('line_number')
            ->get();

        if ($items->isEmpty()) {
            return new IvaNatureApplicationResult;
        }

        $documents = FiscalDocument::query()
            ->whereIn('id', $items->pluck('fiscal_document_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $applied = 0;
        $skippedLocked = 0;
        $affectedDocuments = 0;
        /** @var list<FiscalDocument> $changedDocuments */
        $changedDocuments = [];

        foreach ($items->groupBy('fiscal_document_id') as $documentId => $documentItems) {
            $document = $documents->get((int) $documentId);

            if (! $document instanceof FiscalDocument) {
                continue;
            }

            if ($document->document_type->tradeDirection($document->direction) !== $rule->direction) {
                continue;
            }

            $company = Company::query()->find($document->company_id);

            if (! $company instanceof Company) {
                continue;
            }

            if (! $this->guard->isEditable($company, $document->issue_date)) {
                $skippedLocked += $documentItems->count();

                continue;
            }

            $count = $this->applyToItems($document, $documentItems, [$rule], $actor);

            if ($count > 0) {
                $applied += $count;
                $affectedDocuments++;
                $changedDocuments[] = $document;
            }
        }

        if ($changedDocuments !== []) {
            $this->refresh->handle($changedDocuments);
        }

        return new IvaNatureApplicationResult(
            applied: $applied,
            documents: $affectedDocuments,
            skippedLocked: $skippedLocked,
        );
    }

    /**
     * @param  iterable<int, FiscalDocumentItem>  $items
     * @param  iterable<int, IvaNatureRule>  $rules
     */
    private function applyToItems(
        FiscalDocument $document,
        iterable $items,
        iterable $rules,
        ?User $actor,
    ): int {
        /** @var array<int, array{rule: IvaNatureRule, ids: list<int>, lines: list<int>}> $byRule */
        $byRule = [];
        /** @var array<int, true> $assigned */
        $assigned = [];

        foreach ($items as $item) {
            if (! $item instanceof FiscalDocumentItem) {
                continue;
            }

            if ($item->hasConfirmedIvaNature()) {
                continue;
            }

            $rule = $this->matcher->firstMatch($rules, $item);

            if (! $rule instanceof IvaNatureRule) {
                continue;
            }

            $byRule[$rule->id] ??= ['rule' => $rule, 'ids' => [], 'lines' => []];
            $byRule[$rule->id]['ids'][] = (int) $item->id;
            $byRule[$rule->id]['lines'][] = (int) $item->line_number;
            $assigned[(int) $item->id] = true;
        }

        if ($byRule === []) {
            return 0;
        }

        $now = now();

        DB::transaction(function () use ($byRule, $now): void {
            foreach ($byRule as $bucket) {
                FiscalDocumentItem::query()
                    ->whereIn('id', $bucket['ids'])
                    ->update([
                        'iva_nature' => $bucket['rule']->iva_nature,
                        'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_CONFIRMED,
                        'iva_nature_source' => FiscalDocumentItem::SOURCE_RULE,
                        'iva_nature_rule_id' => $bucket['rule']->id,
                        'iva_nature_note' => null,
                        'iva_nature_reviewed_by' => $bucket['rule']->created_by,
                        'iva_nature_reviewed_at' => $now,
                        'updated_at' => $now,
                    ]);
            }
        });

        $summary = [];
        $lines = [];

        foreach ($byRule as $bucket) {
            $summary[] = [
                'id' => $bucket['rule']->id,
                'match_type' => $bucket['rule']->match_type->value,
                'pattern' => $bucket['rule']->pattern,
                'iva_nature' => $bucket['rule']->iva_nature,
                'items_count' => count($bucket['ids']),
            ];
            $lines = array_merge($lines, $bucket['lines']);
        }

        $this->audit->handle(
            'fiscal_document.iva_nature_rule_applied',
            $document,
            [],
            [
                'rules' => $summary,
                'line_numbers' => array_values($lines),
                'items_count' => count($assigned),
            ],
            $actor?->getKey(),
        );

        return count($assigned);
    }

    /**
     * @param  Builder<FiscalDocumentItem>  $query
     * @return Builder<FiscalDocumentItem>
     */
    private function whereMatchesRule(Builder $query, IvaNatureRule $rule): Builder
    {
        if ($rule->match_type === IvaNatureMatchType::MainCode) {
            return $query->whereRaw("UPPER(TRIM(COALESCE(main_code, ''))) = ?", [$rule->pattern]);
        }

        return $query->where('normalized_description', $rule->pattern);
    }
}
