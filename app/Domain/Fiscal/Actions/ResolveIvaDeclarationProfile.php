<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\IvaQuestion;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\IvaDeclarationProfile;
use App\Domain\Fiscal\Models\PeriodAggregate;

/**
 * Resuelve el cuestionario del paso 2 del 104 (F5-09b).
 *
 * Las preguntas derivadas (ventas, compras, ventas gravadas, ventas 0 % y
 * necesidad de informar valores) se calculan de los agregados del período y
 * no se pueden editar: el SRI las bloquea por la misma razón. Las preguntas de
 * criterio se leen del perfil guardado y, si no existe, toman el valor por
 * defecto del portal (`No`, salvo la 10 que nace sin responder).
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

        $derived = $this->derivedAnswers($company, $year, $startMonth, $kind);

        $answers = [];
        $questions = [];
        $requiresAnswers = false;

        foreach (IvaQuestion::ordered() as $question) {
            $isDerived = $question->isDerived();

            $answer = $isDerived
                ? ($derived[$question->value] ?? false)
                : $this->storedAnswer($storedAnswers, $question);

            $answered = is_bool($answer);

            if ($question->isMandatory() && ! $answered) {
                $requiresAnswers = true;
            }

            if ($answered) {
                $answers[$question->value] = $answer;
            }

            $questions[] = [
                'key' => $question->value,
                'label' => $question->label(),
                'help' => $question->help(),
                'position' => $question->position(),
                'derived' => $isDerived,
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
            // Bloques que el SRI solo muestra con casilleros opcionales
            // (zonas afectadas, preasignaciones) o cuando hay diferimiento.
            'conditional' => false,
            'deferral' => false,
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function derivedAnswers(Company $company, int $year, int $month, PeriodKind $kind): array
    {
        $period = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
            ->first();

        $aggregates = $period instanceof FiscalPeriod
            ? PeriodAggregate::query()->where('fiscal_period_id', $period->id)->get()
            : collect();

        $sales = $aggregates->filter(
            static fn (PeriodAggregate $row): bool => (string) $row->direction === 'sales',
        );
        $purchases = $aggregates->filter(
            static fn (PeriodAggregate $row): bool => (string) $row->direction === 'purchases',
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
     * @param  array<string, mixed>  $answers
     */
    private function storedAnswer(array $answers, IvaQuestion $question): ?bool
    {
        $value = $answers[$question->value] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        return $question->defaultAnswer();
    }
}
