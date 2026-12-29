<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\BuildForm104Draft;
use App\Domain\Fiscal\Actions\DeleteForm104LineOverride;
use App\Domain\Fiscal\Actions\DiagnoseForm104Coverage;
use App\Domain\Fiscal\Actions\FinalizeForm104Declaration;
use App\Domain\Fiscal\Actions\PersistForm104Declaration;
use App\Domain\Fiscal\Actions\ReconcileDeclaration;
use App\Domain\Fiscal\Actions\ResolveIvaDeclarationProfile;
use App\Domain\Fiscal\Actions\SaveForm104LineOverride;
use App\Domain\Fiscal\Actions\SaveIvaDeclarationProfile;
use App\Domain\Fiscal\Actions\TransitionDeclaration;
use App\Domain\Fiscal\Catalogs\Form104OfficialForm;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Exceptions\FiscalDeclarationNotReady;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\DeclarationTransitionRequest;
use App\Http\Requests\Fiscal\FinalizeForm104DeclarationRequest;
use App\Http\Requests\Fiscal\PersistForm104DeclarationRequest;
use App\Http\Requests\Fiscal\SaveForm104LineOverrideRequest;
use App\Http\Requests\Fiscal\SaveIvaDeclarationProfileRequest;
use App\Http\Resources\Form104CoverageResource;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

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
        private readonly FinalizeForm104Declaration $finalize,
        private readonly ResolveIvaDeclarationProfile $resolveProfile,
        private readonly SaveIvaDeclarationProfile $saveProfile,
        private readonly DiagnoseForm104Coverage $coverage,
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
     * Diagnóstico de cobertura por casillero del borrador actual (F5-09h).
     */
    public function coverage(Request $request, Company $company): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);

        [$year, $month, $kind] = $this->periodFrom($request, $company);

        return (new Form104CoverageResource(
            $this->coverage->handle($company, $year, $month, $kind),
        ))->response($request);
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
                $this->kindFor($company, $validated['period_kind'] ?? null),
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
     * Guarda el 104 como declaración definitiva (F5-09g).
     *
     * Encadena `draft → in_review → approved` para conservar el historial y
     * dejar el contenido inmutable. Solo `owner` y `accountant` pueden cerrar.
     */
    public function finalize(FinalizeForm104DeclarationRequest $request, Company $company): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $validated = $request->validated();

        try {
            $declaration = $this->finalize->handle(
                $company,
                $user,
                (int) $validated['year'],
                (int) $validated['month'],
                $this->kindFor($company, $validated['period_kind'] ?? null),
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

        return response()->json(['data' => $this->declarationPayload($declaration)]);
    }

    /**
     * Cuestionario del paso 2 del 104 para el período (F5-09b).
     */
    public function profile(Request $request, Company $company): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);

        [$year, $month, $kind] = $this->periodFrom($request, $company);

        return response()->json([
            'data' => $this->resolveProfile->handle($company, $year, $month, $kind),
        ]);
    }

    /**
     * Confirma el cuestionario del paso 2 y devuelve el borrador recalculado.
     */
    public function saveProfile(SaveIvaDeclarationProfileRequest $request, Company $company): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $validated = $request->validated();
        $kind = $this->kindFor($company, $validated['period_kind'] ?? null);
        $year = (int) $validated['year'];
        $month = $kind->startMonth((int) $validated['month']);

        /** @var array<string, mixed> $answers */
        $answers = is_array($validated['answers'] ?? null) ? $validated['answers'] : [];

        try {
            $this->saveProfile->handle($company, $user, $year, $month, $kind, $answers);
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        } catch (InvalidArgumentException $exception) {
            return ProblemDetails::make(
                422,
                'iva-profile-incomplete',
                'El cuestionario está incompleto',
                $exception->getMessage(),
            );
        }

        return response()->json($this->payload(
            $this->build->handle($company, $year, $month, $kind),
        ));
    }

    /**
     * Confirma el valor de un casillero del 104.
     *
     * Devuelve el borrador recalculado con el override aplicado, en la misma
     * forma que el `GET`, para que la UI no tenga que volver a pedirlo.
     */
    public function saveOverride(SaveForm104LineOverrideRequest $request, Company $company, string $lineCode): JsonResponse
    {
        abort_unless(Form104OfficialForm::isEditableField($lineCode), 404);

        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $validated = $request->validated();
        $kind = $this->kindFor($company, $validated['period_kind'] ?? null);
        $year = (int) $validated['year'];
        $month = $kind->startMonth((int) $validated['month']);

        try {
            $this->saveLineOverride->handle(
                $company,
                $user,
                $year,
                $month,
                $lineCode,
                (int) $validated['value_cents'],
                (string) $validated['reason'],
                $kind,
            );
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        }

        return response()->json($this->payload(
            $this->build->handle($company, $year, $month, $kind),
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
        abort_unless(Form104OfficialForm::isEditableField($lineCode), 404);

        $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            'month' => ['required', 'integer', 'between:1,12'],
            'period_kind' => ['nullable', 'string', Rule::in(PeriodKind::values())],
        ]);

        $kind = $this->kindFor($company, $request->input('period_kind'));
        $year = (int) $request->input('year');
        $month = $kind->startMonth((int) $request->input('month'));

        try {
            $this->deleteLineOverride->handle($company, $year, $month, $lineCode, $kind);
        } catch (DeclarationLifecycleViolation $exception) {
            return $this->lifecycleProblem($exception);
        }

        return response()->json($this->payload(
            $this->build->handle($company, $year, $month, $kind),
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
     * Declaraciones previas del 104 (F5-09b).
     *
     * Alimenta la tabla de entrada del formulario: período, tipo, versión,
     * estado y total a pagar. Los filtros son opcionales y se combinan; la
     * respuesta se pagina para no traer el histórico completo del estudio.
     */
    public function declarationIndex(Request $request, Company $company): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'period_kind' => ['nullable', 'string', Rule::in(PeriodKind::values())],
            'status' => ['nullable', 'string', Rule::enum(DeclarationStatus::class)],
            'search' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
        ]);

        $query = TaxDeclaration::query()
            ->where('company_id', $company->id)
            ->where('form_code', Form104Draft::FORM_CODE)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->orderByDesc('version')
            ->orderByDesc('id');

        if (isset($validated['year'])) {
            $query->where('year', (int) $validated['year']);
        }

        if (isset($validated['period_kind'])) {
            $query->where('period_kind', $validated['period_kind']);
        }

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $search = trim((string) ($validated['search'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('filed_reference', 'ilike', '%'.$search.'%')
                    ->orWhereRaw('year::text ILIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('month::text ILIKE ?', ['%'.$search.'%']);
            });
        }

        $perPage = max(1, min((int) ($validated['per_page'] ?? 15), 50));

        $declarations = $query->paginate($perPage);

        return response()->json([
            'data' => $declarations->getCollection()
                ->map(fn (TaxDeclaration $declaration): array => $this->declarationSummary($declaration))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $declarations->currentPage(),
                'last_page' => $declarations->lastPage(),
                'per_page' => $declarations->perPage(),
                'total' => $declarations->total(),
            ],
        ]);
    }

    /**
     * Detalle de una declaración concreta, con la foto del formulario que se
     * guardó. La tabla la usa para «Ver» sin recalcular el período.
     */
    public function declarationShow(Company $company, TaxDeclaration $declaration): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);
        abort_unless($declaration->company_id === $company->id, 404);
        abort_unless($declaration->form_code === Form104Draft::FORM_CODE, 404);

        return response()->json([
            'data' => $this->declarationPayload($declaration),
        ]);
    }

    /**
     * Diagnóstico de cobertura de una declaración persistida concreta.
     *
     * Devuelve la cobertura de la foto guardada y su comparación contra el
     * borrador actual del mismo período (F5-09h).
     */
    public function declarationCoverage(Company $company, TaxDeclaration $declaration): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        Gate::authorize('viewAny', TaxDeclaration::class);
        abort_unless($declaration->company_id === $company->id, 404);
        abort_unless($declaration->form_code === Form104Draft::FORM_CODE, 404);

        return (new Form104CoverageResource(
            $this->coverage->forDeclaration($company, $declaration),
        ))->response(request());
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
            'period_kind' => ['nullable', 'string', Rule::in(PeriodKind::values())],
        ]);

        $kind = $this->kindFor($company, $request->query('period_kind'));
        $year = (int) $request->query('year', (string) now()->year);
        $month = $kind->startMonth((int) $request->query('month', (string) now()->month));

        $declaration = TaxDeclaration::query()
            ->where('company_id', $company->id)
            ->where('form_code', Form104Draft::FORM_CODE)
            ->where('year', $year)
            ->where('month', $month)
            ->where('period_kind', $kind->value)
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

        [$year, $month, $kind] = $this->periodFrom($request, $company);

        $draft = $this->build->handle($company, $year, $month, $kind);

        return response()->json($this->payload($draft));
    }

    /**
     * Año, mes de inicio y periodicidad pedidos en la query string.
     *
     * @return array{0: int, 1: int, 2: PeriodKind}
     */
    private function periodFrom(Request $request, Company $company): array
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'period_kind' => ['nullable', 'string', Rule::in(PeriodKind::values())],
        ]);

        $kind = $this->kindFor($company, $validated['period_kind'] ?? null);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = $kind->startMonth((int) ($validated['month'] ?? now()->month));

        return [$year, $month, $kind];
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    private function payload(Form104Draft $draft): array
    {
        return ['data' => $draft->toArray()];
    }

    /**
     * Fila de la tabla de declaraciones previas.
     *
     * El total sale de la foto guardada (`902`), no del cálculo actual: la
     * tabla cuenta lo que se declaró, no lo que el período calcularía hoy.
     *
     * @return array<string, mixed>
     */
    private function declarationSummary(TaxDeclaration $declaration): array
    {
        /** @var list<mixed> $lines */
        $lines = is_array($declaration->payload['lines'] ?? null) ? $declaration->payload['lines'] : [];

        $valueOf = static function (string $field) use ($lines): ?int {
            foreach ($lines as $line) {
                if (is_array($line) && ($line['field'] ?? null) === $field) {
                    $value = $line['value_cents'] ?? null;

                    return is_int($value) ? $value : null;
                }
            }

            return null;
        };

        return [
            'id' => $declaration->id,
            'year' => (int) $declaration->year,
            'month' => (int) $declaration->month,
            'period_kind' => $declaration->kind()->value,
            'period_label' => $declaration->periodLabel(),
            'version' => (int) $declaration->version,
            'status' => $declaration->status->value,
            'status_label' => $declaration->status->label(),
            'editable' => $declaration->status === DeclarationStatus::Draft,
            'tax_caused_cents' => $valueOf('601'),
            'total_cents' => $valueOf('902'),
            'checksum' => $declaration->checksum,
            'pdf_path' => $declaration->pdf_path,
            'xlsx_path' => $declaration->xlsx_path,
            'created_at' => $declaration->created_at?->toIso8601String(),
            'updated_at' => $declaration->updated_at?->toIso8601String(),
            'approved_at' => $declaration->approved_at?->toIso8601String(),
            'filed_at' => $declaration->filed_at?->toIso8601String(),
            'filed_reference' => $declaration->filed_reference,
        ];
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
            'period_kind' => $declaration->kind()->value,
            'period_label' => $declaration->periodLabel(),
            'version' => (int) $declaration->version,
            'status' => $declaration->status->value,
            'status_label' => $declaration->status->label(),
            'checksum' => $declaration->checksum,
            'pdf_path' => $declaration->pdf_path,
            'xlsx_path' => $declaration->xlsx_path,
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

    /**
     * Periodicidad explícita de la petición o, si falta, la del contribuyente.
     */
    private function kindFor(Company $company, mixed $value): PeriodKind
    {
        if (is_string($value) && $value !== '') {
            return PeriodKind::fromValue($value);
        }

        return PeriodKind::from($company->iva_periodicity->value);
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
