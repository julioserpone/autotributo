<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\IvaQuestion;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\IvaDeclarationProfile;
use App\Domain\Fiscal\Models\PeriodAggregate;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\Sri\Enums\SriDocumentType;
use Illuminate\Support\Collection;

/**
 * Resuelve el cuestionario del paso 2 del 104 (F5-09b).
 *
 * Las preguntas derivadas (1 valores, 1.4 ventas, 1.4.1 ventas 0 %,
 * 1.4.2 ventas gravadas y 1.5 compras) se calculan de los agregados del
 * período y no se pueden editar: el SRI las bloquea por la misma razón.
 * Comercio exterior/activos fijos (1.1), notas de crédito (1.2), turismo (1.3)
 * y retenciones (1.6) se **determinan automáticamente** desde los comprobantes
 * y agregados, pero el contribuyente puede corregirlas. Las preguntas de
 * criterio 1.7 (materiales de construcción) y 1.8 (sustitutiva) nacen en «No» y
 * el usuario puede cambiarlas.
 *
 * El resultado no persiste nada: es la vista que consumen el asistente y el
 * borrador. `requires_answers` indica si falta una respuesta obligatoria.
 */
final readonly class ResolveIvaDeclarationProfile
{
    /**
     * @return array<string, mixed>
     */
    public function handle(Company $company, int $year, int $month, PeriodKind $kind): array
    {
        $startMonth = $kind->startMonth($month);

        $stored = IvaDeclarationProfile::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $startMonth)
            ->where('period_kind', $kind->value)
            ->first();

        $storedAnswers = $stored instanceof IvaDeclarationProfile && is_array($stored->answers)
            ? $stored->answers
            : [];

        $period = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $startMonth)
            ->where('period_kind', $kind->value)
            ->first();

        /** @var Collection<int, PeriodAggregate> $aggregates */
        $aggregates = $period instanceof FiscalPeriod
            ? PeriodAggregate::query()->where('fiscal_period_id', $period->id)->get()
            : collect();

        $derived = $this->derivedAnswers($aggregates);
        $suggested = $this->suggestedAnswers($company, $period, $aggregates);

        $answers = [];
        $questions = [];
        $requiresAnswers = false;

        foreach (IvaQuestion::ordered() as $question) {
            $isDerived = $question->isDerived();
            $isSuggested = $question->isSuggested();
            $suggestion = $isSuggested ? ($suggested[$question->value] ?? false) : null;

            if ($isDerived) {
                $answer = $derived[$question->value] ?? false;
            } elseif ($isSuggested) {
                // La determinación automática es el valor inicial; una respuesta
                // guardada (confirmada por el contribuyente) siempre manda.
                $answer = $this->storedAnswer($storedAnswers, $question) ?? $suggestion;
            } else {
                // 1.7 (materiales de construcción) y 1.8 (sustitutiva) nacen en
                // «No» si no hay respuesta guardada.
                $answer = $this->storedAnswer($storedAnswers, $question)
                    ?? $question->defaultAnswer();
            }

            $answered = is_bool($answer);

            if ($question->isMandatory() && ! $answered) {
                $requiresAnswers = true;
            }

            if ($answered) {
                $answers[$question->value] = $answer;
            }

            $questions[] = [
                'key' => $question->value,
                'number' => $question->number(),
                'parent' => $question->parentKey(),
                'label' => $question->label(),
                'help' => $question->help(),
                'position' => $question->position(),
                'derived' => $isDerived,
                'suggested' => $isSuggested,
                'suggestion' => $suggestion,
                'mandatory' => $question->isMandatory(),
                'editable' => ! $isDerived,
                'answer' => $answer,
                'answered' => $answered,
            ];
        }

        return [
            'period_kind' => $kind->value,
            'period_label' => $kind->labelFor($year, $startMonth),
            'year' => $year,
            'month' => $startMonth,
            'source' => $stored instanceof IvaDeclarationProfile
                && $stored->confirmed_at !== null
                ? IvaDeclarationProfile::SOURCE_CONFIRMED
                : IvaDeclarationProfile::SOURCE_DERIVED,
            'confirmed' => $stored instanceof IvaDeclarationProfile && $stored->confirmed_at !== null,
            'confirmed_at' => $stored?->confirmed_at?->toIso8601String(),
            'confirmed_by' => $stored?->confirmer?->name,
            'requires_answers' => $requiresAnswers,
            'answers' => $answers,
            'questions' => $questions,
        ];
    }

    /**
     * Visibilidad de bloques según las respuestas del perfil.
     *
     * Se usa tanto en el catálogo como en el borrador para no repetir el
     * mapeo pregunta → bloque. Una respuesta ausente se interpreta como `No`.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, bool>
     */
    public static function visibilityFor(array $answers): array
    {
        $answered = static fn (IvaQuestion $question): bool => ($answers[$question->value] ?? false) === true;

        $foreignTrade = $answered(IvaQuestion::ForeignTradeOrFixedAssets);

        return [
            'foreign_trade' => $foreignTrade,
            'exports' => $foreignTrade,
            'tourism' => $answered(IvaQuestion::Tourism),
            'construction' => $answered(IvaQuestion::ConstructionMaterials),
            'retentions' => $answered(IvaQuestion::Withholdings),
            'credit_notes' => $answered(IvaQuestion::CreditNotes),
            'substitute' => $answered(IvaQuestion::SubstituteDeclaration),
            // Bloques que el SRI solo muestra con casilleros opcionales
            // (zonas afectadas, preasignaciones) o cuando hay diferimiento.
            'conditional' => false,
            'deferral' => false,
        ];
    }

    /**
     * Respuestas bloqueadas: se calculan de los agregados del período.
     *
     * @param  Collection<int, PeriodAggregate>  $aggregates
     * @return array<string, bool>
     */
    private function derivedAnswers(Collection $aggregates): array
    {
        // Solo facturas, liquidaciones de compra y notas de crédito/débito
        // describen ventas o compras del período: las retenciones (07) usan
        // `direction` para señalar quien retuvo, no la operación comercial.
        $commercialTypes = [
            SriDocumentType::FiscalDocument->value,
            SriDocumentType::PurchaseSettlement->value,
            SriDocumentType::CreditNote->value,
            SriDocumentType::DebitNote->value,
        ];

        $sales = $aggregates->filter(
            static fn (PeriodAggregate $row): bool => (string) $row->direction === 'sales'
                && in_array((string) $row->document_type, $commercialTypes, true),
        );
        $purchases = $aggregates->filter(
            static fn (PeriodAggregate $row): bool => (string) $row->direction === 'purchases'
                && in_array((string) $row->document_type, $commercialTypes, true),
        );

        $hasSales = $sales->contains(static fn (PeriodAggregate $row): bool => (int) $row->base_cents > 0);
        $hasPurchases = $purchases->contains(static fn (PeriodAggregate $row): bool => (int) $row->base_cents > 0);

        return [
            IvaQuestion::RequiresValues->value => $hasSales || $hasPurchases,
            IvaQuestion::HasSales->value => $hasSales,
            IvaQuestion::HasPurchases->value => $hasPurchases,
            IvaQuestion::TaxedSales->value => $sales->contains(
                static fn (PeriodAggregate $row): bool => (int) $row->base_cents > 0 && (float) $row->rate > 0,
            ),
            IvaQuestion::ZeroRateSales->value => $sales->contains(
                static fn (PeriodAggregate $row): bool => (int) $row->base_cents > 0 && (float) $row->rate <= 0,
            ),
        ];
    }

    /**
     * Respuestas sugeridas por los comprobantes del período.
     *
     * No bloquean: el contribuyente puede cambiarlas y su respuesta guardada
     * prevalece sobre la sugerencia.
     *
     * @param  Collection<int, PeriodAggregate>  $aggregates
     * @return array<string, bool>
     */
    private function suggestedAnswers(
        Company $company,
        ?FiscalPeriod $period,
        Collection $aggregates,
    ): array {
        // Tarifa reducida de turismo (8 %): comprobantes de venta o compra.
        $tourism = $aggregates->contains(
            static fn (PeriodAggregate $row): bool => abs((float) $row->rate - 8.0) < 0.0001
                || (string) $row->sri_percentage_code === '8',
        );

        // Retenciones practicadas: comprobante de retención emitido por la
        // empresa (dirección `purchases` en la lectura tributaria) con monto.
        $withholdings = $aggregates->contains(
            static fn (PeriodAggregate $row): bool => (string) $row->document_type === SriDocumentType::Withholding->value
                && (string) $row->direction === 'purchases'
                && (int) $row->retention_cents > 0,
        );

        // Notas de crédito o débito emitidas o recibidas en el período.
        $creditNotes = $aggregates->contains(
            static fn (PeriodAggregate $row): bool => in_array(
                (string) $row->document_type,
                [SriDocumentType::CreditNote->value, SriDocumentType::DebitNote->value],
                true,
            ),
        );

        $foreignTrade = $period instanceof FiscalPeriod
            && ($this->hasForeignCounterparty($company, $period) || $this->hasFixedAssets($company));

        return [
            IvaQuestion::ForeignTradeOrFixedAssets->value => $foreignTrade,
            IvaQuestion::CreditNotes->value => $creditNotes,
            IvaQuestion::Tourism->value => $tourism,
            IvaQuestion::Withholdings->value => $withholdings,
        ];
    }

    /**
     * Señal de comercio exterior: contraparte con identificación que no es un
     * RUC ecuatoriano de 13 dígitos en un comprobante del período.
     */
    private function hasForeignCounterparty(Company $company, FiscalPeriod $period): bool
    {
        return FiscalDocument::query()
            ->where('company_id', $company->id)
            ->whereBetween('issue_date', [
                $period->startsAt()->toDateString(),
                $period->endsAt()->toDateString(),
            ])
            ->where(static function ($query): void {
                $query->whereRaw("issuer_ruc !~ '^[0-9]{13}$'")
                    ->orWhereRaw("receiver_ruc !~ '^[0-9]{13}$'");
            })
            ->exists();
    }

    /**
     * Señal de activos fijos: algún ítem de los comprobantes recibidos de la
     * empresa está clasificado en la rama `activo_fijo` (propiedades, planta y
     * equipo, incluidos sus hijos) o en una subcategoría de ella.
     */
    private function hasFixedAssets(Company $company): bool
    {
        return FiscalDocumentItem::query()
            ->whereHas('fiscal_document', static function ($query) use ($company): void {
                $query->where('company_id', $company->id);
            })
            ->whereHas('classification.expenseCategory', static function ($query): void {
                $query->where(static function ($categories): void {
                    $categories->where('code', 'activo_fijo')
                        ->orWhereHas('parent', static function ($parent): void {
                            $parent->where('code', 'activo_fijo');
                        });
                });
            })
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function storedAnswer(array $answers, IvaQuestion $question): ?bool
    {
        $value = $answers[$question->value] ?? null;

        return is_bool($value) ? $value : null;
    }
}
