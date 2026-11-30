<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\BuildForm104Draft;
use App\Domain\Fiscal\Actions\PersistForm104Declaration;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Exceptions\FiscalDeclarationNotReady;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\PersistForm104DeclarationRequest;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Formulario 104.
 *
 * `GET` devuelve el borrador derivado de `period_aggregates` (F4-09) y `POST`
 * genera y persiste la declaración versionada (F5-02). El cierre del período,
 * el ciclo de vida y las exportaciones son de F5-05.
 */
final class Form104Controller extends Controller
{
    public function __construct(
        private readonly BuildForm104Draft $build,
        private readonly PersistForm104Declaration $persist,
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
            );
        } catch (FiscalDeclarationNotReady $exception) {
            return ProblemDetails::make(
                422,
                'fiscal-declaration-not-ready',
                'El período no está listo',
                $exception->getMessage(),
            );
        }

        return response()->json(['data' => $this->declarationPayload($declaration)], 201);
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
        return [
            'id' => $declaration->id,
            'form_code' => $declaration->form_code,
            'year' => (int) $declaration->year,
            'month' => (int) $declaration->month,
            'version' => (int) $declaration->version,
            'status' => $declaration->status,
            'previous_declaration_id' => $declaration->previous_declaration_id,
            'locked_at' => $declaration->locked_at?->toIso8601String(),
            'created_at' => $declaration->created_at?->toIso8601String(),
            'updated_at' => $declaration->updated_at?->toIso8601String(),
            'payload' => $declaration->payload,
        ];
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
