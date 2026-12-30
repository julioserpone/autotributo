<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\BuildForm103Draft;
use App\Domain\Fiscal\Actions\PersistForm103Declaration;
use App\Domain\Fiscal\Actions\TransitionDeclaration;
use App\Domain\Fiscal\Data\Form103Draft;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Fiscal\Models\DeclarationStatusEvent;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\DeclarationTransitionRequest;
use App\Http\Requests\Fiscal\PersistForm103DeclarationRequest;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class Form103Controller extends Controller
{
    public function __construct(
        private readonly BuildForm103Draft $build,
        private readonly PersistForm103Declaration $persist,
        private readonly TransitionDeclaration $transition,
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

    public function store(PersistForm103DeclarationRequest $request, Company $company): JsonResponse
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
        } catch (DeclarationLifecycleViolation $exception) {
            return ProblemDetails::make(
                $exception->statusCode(),
                'declaration-lifecycle-violation',
                'El ciclo de vida no permite esta acción',
                $exception->getMessage(),
            );
        }

        return response()->json(['data' => $this->declarationPayload($declaration)], 201);
    }

    public function submit(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::InReview);
    }

    public function requestChanges(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::Draft);
    }

    public function approve(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::Approved);
    }

    public function file(DeclarationTransitionRequest $request, Company $company, TaxDeclaration $declaration): JsonResponse
    {
        return $this->applyTransition($request, $company, $declaration, DeclarationStatus::Filed);
    }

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
            ->where('form_code', Form103Draft::FORM_CODE)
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

        abort_unless($declaration->company_id === $company->id, 404);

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
            return ProblemDetails::make(
                $exception->statusCode(),
                'declaration-lifecycle-violation',
                'El ciclo de vida no permite esta acción',
                $exception->getMessage(),
            );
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

        return response()->json(['data' => $draft->toArray()]);
    }

    /** @return array<string, mixed> */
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
