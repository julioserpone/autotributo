<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\FiscalDocuments\Actions\ApplyIvaNatureRules;
use App\Domain\FiscalDocuments\Actions\DeleteIvaNatureRule;
use App\Domain\FiscalDocuments\Actions\SaveIvaNatureRule;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Http\Controllers\Controller;
use App\Http\Requests\FiscalDocuments\StoreIvaNatureRuleRequest;
use App\Http\Resources\IvaNatureRuleResource;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Reglas de naturaleza IVA definidas por el contador (F5-09c).
 *
 * Consultar requiere `fiscal_documents.view`; guardar, aplicar y eliminar
 * requieren `rules.manage`. Las reglas son del tenant y de una dirección
 * comercial; aplicar solo afecta líneas pendientes de períodos abiertos.
 */
final class IvaNatureRuleController extends Controller
{
    public function __construct(
        private readonly SaveIvaNatureRule $saveRule,
        private readonly ApplyIvaNatureRules $applyRules,
        private readonly DeleteIvaNatureRule $deleteRule,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', IvaNatureRule::class);

        $query = IvaNatureRule::query()->with('creator');

        $direction = trim((string) $request->query('direction', ''));

        if (in_array($direction, ['sales', 'purchases'], true)) {
            $query->where('direction', $direction);
        }

        return IvaNatureRuleResource::collection(
            $query->orderBy('direction')->orderBy('match_type')->orderBy('pattern')->get(),
        );
    }

    public function store(StoreIvaNatureRuleRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $validated = $request->validated();

        try {
            $saved = $this->saveRule->handle($validated, $actor);
        } catch (InvalidArgumentException $exception) {
            return ProblemDetails::validation(['pattern' => [$exception->getMessage()]], $exception->getMessage());
        }

        $applied = 0;
        $skippedLocked = 0;

        if ((bool) ($validated['apply_pending'] ?? false)) {
            $result = $this->applyRules->forRule($saved->rule, $actor);
            $applied = $result->applied;
            $skippedLocked = $result->skippedLocked;
        }

        return (new IvaNatureRuleResource($saved->rule->load('creator')))
            ->additional([
                'meta' => [
                    'created' => $saved->created,
                    'applied' => $applied,
                    'skipped_locked' => $skippedLocked,
                ],
            ])
            ->response()
            ->setStatusCode($saved->created ? 201 : 200);
    }

    public function apply(Request $request, IvaNatureRule $iva_nature_rule): JsonResponse
    {
        Gate::authorize('update', $iva_nature_rule);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $result = $this->applyRules->forRule($iva_nature_rule, $actor);

        return response()->json(['data' => $result->toArray()]);
    }

    public function destroy(Request $request, IvaNatureRule $iva_nature_rule): Response
    {
        Gate::authorize('delete', $iva_nature_rule);

        $actor = $request->user();
        abort_unless($actor instanceof User, 401);

        $this->deleteRule->handle($iva_nature_rule, $actor);

        return response()->noContent();
    }
}
