<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Guarda el 104 como declaración **definitiva** (F5-09g).
 *
 * El portal del SRI ofrece dos salidas: «Guardar borrador» y presentar. En
 * autotributo la declaración definitiva es la que queda aprobada y bloqueada:
 * no se puede modificar sin generar una versión nueva. Para no saltarse el
 * ciclo de vida (F5-05), la operación encadena las transiciones reales
 * `draft → in_review → approved`, de modo que el historial conserva quién la
 * guardó y cuándo, y la reconciliación sigue siendo obligatoria.
 */
final readonly class FinalizeForm104Declaration
{
    public function __construct(
        private PersistForm104Declaration $persist,
        private TransitionDeclaration $transition,
    ) {}

    public function handle(
        Company $company,
        User $user,
        int $year,
        int $month,
        PeriodKind|string $kind = PeriodKind::Monthly,
        ?string $reason = null,
    ): TaxDeclaration {
        $kind = $kind instanceof PeriodKind ? $kind : PeriodKind::fromValue($kind);

        return DB::transaction(function () use ($company, $user, $year, $month, $kind, $reason): TaxDeclaration {
            $declaration = $this->persist->handle($company, $user, $year, $month, $reason, $kind);

            if ($declaration->status === DeclarationStatus::Draft) {
                $declaration = $this->transition->handle(
                    $company,
                    $declaration,
                    $user,
                    DeclarationStatus::InReview,
                    $reason,
                );
            }

            if ($declaration->status === DeclarationStatus::InReview) {
                $declaration = $this->transition->handle(
                    $company,
                    $declaration,
                    $user,
                    DeclarationStatus::Approved,
                    $reason,
                );
            }

            return $declaration;
        });
    }
}
