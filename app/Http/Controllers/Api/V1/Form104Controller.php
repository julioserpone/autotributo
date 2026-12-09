<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\BuildForm104Draft;
use App\Domain\Fiscal\Actions\DeleteForm104LineOverride;
use App\Domain\Fiscal\Actions\PersistForm104Declaration;
use App\Domain\Fiscal\Actions\ReconcileDeclaration;
use App\Domain\Fiscal\Actions\SaveForm104LineOverride;
use App\Domain\Fiscal\Actions\TransitionDeclaration;
use App\Domain\Fiscal\Catalogs\Form104OfficialForm;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Exceptions\FiscalDeclarationNotReady;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\DeclarationTransitionRequest;
use App\Http\Requests\Fiscal\PersistForm104DeclarationRequest;
use App\Http\Requests\Fiscal\SaveForm104LineOverrideRequest;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Formulario 104.
 *
 * `GET` devuelve el borrador recalculado desde `period_aggregates`; `POST`
 * genera la declaración versionada (F5-02) y las rutas anidadas mueven su
 * ciclo de vida (F5-05). La exportación y el cierre del período son de F5-08.
 */
final class Form104Controller extends Controller
{
    public function __construct(
        private readonly BuildForm104Draft $build,
        private readonly PersistForm104Declaration $persist,
        private readonly TransitionDeclaration $transition,
        private readonly ReconcileDeclaration $reconcile,
        private readonly SaveForm104LineOverride $saveLineOverride,
        private readonly DeleteForm104LineOverride $deleteLineOverride,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $company = $this->resolveCompany($request);

        abort_unless($company instanceof Company, 404);

        return $this->buildFor($request, $company);
    }

    public function show(Request $request, Company $company): JsonResponse
    {
        return $this->buildFor($request, $company);
    }

    /**
     * Genera y persiste el borrador del 104 para el período indicado.
     *
     * Si la última versión ya está en revisión, aprobada o presentada, el
     * cuerpo debe traer `reason` y se crea la versión siguiente.
     */
    public function store(PersistForm104DeclarationRequest $request, Company $company): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $validated = $request->validated();

        try {
            $declaration = $this->persist->handle(
                $company,
                $user,
                (int) $validated['year'],
                (int) $validated['month'],
                $validated['reason'] ?? null,
            );
        } catch (FiscalDeclarationNotReady $exception) {
            return ProblemDetails::make(
                422,
                'fiscal-declaration-not-ready',
                'El período no está listo',
                $exception->getMessage(),
            );
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        }

        return response()->json(['data' => $this->declarationPayload($declaration)], 201);
    }

    /**
     * Confirma el valor de un casillero del 104.
     *
     * Devuelve el borrador recalculado con el override aplicado, en la misma
     * forma que el `GET`, para que la UI no tenga que volver a pedirlo.
     */
    public function saveOverride(SaveForm104LineOverrideRequest $request, Company $company, string $lineCode): JsonResponse
    {
        abort_unless(Form104OfficialForm::hasField($lineCode), 404);

        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $validated = $request->validated();

        try {
            $this->saveLineOverride->handle(
                $company,
                $user,
                (int) $validated['year'],
                (int) $validated['month'],
                $lineCode,
                (int) $validated['value_cents'],
                (string) $validated['reason'],
            );
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        }

        return response()->json($this->payload(
            $this->build->handle($company, (int) $validated['year'], (int) $validated['month']),
        ));
    }

    /**
     * Retira la confirmación manual de un casillero y devuelve el borrador
     * recalculado.
     */
    public function deleteOverride(Request $request, Company $company, string $lineCode): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('create', TaxDeclaration::class);
        abort_unless(Form104OfficialForm::hasField($lineCode), 404);

        $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
        ]);

        $year = (int) $request->input('year');
        $month = (int) $request->input('month');

        try {
            $this->deleteLineOverride->handle($company, $year, $month, $lineCode);
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        }

        return response()->json($this->payload(
            $this->build->handle($company, $year, $month),
        ));
    }

    /**
     * Envía el borrador a revisión.
     */
    public function submit(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::InReview);
    }

    /**
     * Devuelve la declaración a borrador (la revisión pide cambios).
     */
    public function requestChanges(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::Draft);
    }

    /**
     * Aprueba la declaración; desde aquí el contenido es inmutable.
     */
    public function approve(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::Approved);
    }

    /**
     * Registra la presentación ante el SRI con su referencia.
     */
    public function file(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::Filed);
    }

    /**
     * Reporte de reconciliación: diferencias entre la declaración y el cálculo actual.
     */
    public function reconciliation(Request $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);

        abort_unless($declaration->company_id === $company->id, 404);

        $differences = $this->reconcile->handle($declaration);

        return response()->json([
            'data' => [
                'has_differences' => $differences !== [],
                'differences' => $differences,
            ],
        ]);
    }

    /**
     * Última declaración persistida del período (o `null` si no existe).
     */
    public function declaration(Request $request, Company $company): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);

        $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);

        $year = (int) $request->query('year', (string) now()->year);
        $month = (int) $request->query('month', (string) now()->month);

        $declaration = TaxDeclaration::query()
            ->where('company_id', $company->id)
            ->where('form_code', Form104Draft::FORM_CODE)
            ->where('year', $year)
            ->where('month', $month)
            ->orderByDesc('version')
            ->first();

        return response()->json([
            'data' => $declaration instanceof TaxDeclaration
                ? $this->declarationPayload($declaration)
                : null,
        ]);
    }

    private function applyTransition(
        DeclarationTransitionRequest $request,
        Company $company,
        TaxDeclaration $declaration,
        DeclarationStatus $target,
    ): JsonResponse {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        try {
            $updated = $this->transition->handle(
                $company,
                $declaration,
                $user,
                $target,
                $request->string('reason')->toString() ?: null,
                $request->string('filed_reference')->toString() ?: null,
            );
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        }

        return response()->json(['data' => $this->declarationPayload($updated)]);
    }

    private function buildFor(Request $request, Company $company): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);

        Gate::authorize('viewAny', FormLine::class);

        $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);

        $year = (int) $request->query('year', (string) now()->year);
        $month = (int) $request->query('month', (string) now()->month);

        $draft = $this->build->handle($company, $year, $month);

        return response()->json($this->payload($draft));
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    private function payload(Form104Draft $draft): array
    {
        return ['data' => $draft->toArray()];
    }

    /**
     * @return array<string, mixed>
     */
    private function declarationPayload(TaxDeclaration $declaration): array
    {
        $declaration->loadMissing('statusEvents.user');

        return [
            'id' => $declaration->id,
            'form_code' => $declaration->form_code,
            'year' => (int) $declaration->year,
            'month' => (int) $declaration->month,
            'version' => (int) $declaration->version,
            'status' => $declaration->status->value,
            'status_label' => $declaration->status->label(),
            'checksum' => $declaration->checksum,
            'supersedes_id' => $declaration->supersedes_id,
            'approved_at' => $declaration->approved_at?->toIso8601String(),
            'filed_at' => $declaration->filed_at?->toIso8601String(),
            'filed_reference' => $declaration->filed_reference,
            'locked_at' => $declaration->locked_at?->toIso8601String(),
            'created_at' => $declaration->created_at?->toIso8601String(),
            'updated_at' => $declaration->updated_at?->toIso8601String(),
            'history' => $declaration->statusEvents
                ->map(static fn (DeclarationStatusEvent $event): array => [
                    'from_status' => $event->from_status?->value,
                    'to_status' => $event->to_status->value,
                    'reason' => $event->reason,
                    'user_name' => $event->user?->name,
                    'created_at' => $event->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'payload' => $declaration->payload,
        ];
    }

    private function lifecycleProblem(DeclarationLifecycleViolation $exception): JsonResponse
    {
        return ProblemDetails::make(
            $exception->statusCode(),
            'declaration-lifecycle-violation',
            'El ciclo de vida no permite esta acción',
            $exception->getMessage(),
        );
    }

    private function resolveCompany(Request $request): ?Company
    {
        $companyId = $request->query('company_id');

        if (! is_string($companyId) || $companyId === '') {
            return Company::query()->orderBy('id')->first();
        }

        return is_numeric($companyId)
            ? Company::query()->find((int) $companyId)
            : Company::query()->where('public_id', $companyId)->first();
    }
}
