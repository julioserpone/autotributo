<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\FiscalDocuments\Actions\ApplyIvaNatureRules;
use App\Domain\FiscalDocuments\Actions\BulkConfirmItemIvaNatures;
use App\Domain\FiscalDocuments\Actions\ConfirmFiscalDocumentItemIvaNature;
use App\Domain\FiscalDocuments\Actions\RevertFiscalDocumentItemIvaNature;
use App\Domain\FiscalDocuments\Actions\SaveIvaNatureRule;
use App\Domain\FiscalDocuments\Enums\IvaNatureMatchType;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Http\Controllers\Controller;
use App\Http\Requests\FiscalDocuments\BulkConfirmFiscalDocumentItemIvaNatureRequest;
use App\Http\Requests\FiscalDocuments\ConfirmFiscalDocumentItemIvaNatureRequest;
use App\Http\Resources\FiscalDocumentItemResource;
use App\Http\Resources\IvaNatureRuleResource;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Captura y revisión humana de la naturaleza IVA por línea (F5-09c).
 *
 * Requiere `fiscal_documents.review` (vía `update` del comprobante) y se
 * bloquea en períodos cerrados. La naturaleza no se infiere del código ATS.
 * Con `create_rule` se guarda además una regla explícita del estudio y se
 * aplica a las líneas pendientes de períodos abiertos (requiere `rules.manage`).
 */
final class FiscalDocumentItemIvaNatureController extends Controller
{
    public function __construct(
        private readonly ConfirmFiscalDocumentItemIvaNature $confirm,
        private readonly BulkConfirmItemIvaNatures $bulkConfirm,
        private readonly RevertFiscalDocumentItemIvaNature $revert,
        private readonly SaveIvaNatureRule $saveRule,
        private readonly ApplyIvaNatureRules $applyRules,
    ) {}

    public function update(
        ConfirmFiscalDocumentItemIvaNatureRequest $request,
        FiscalDocument $fiscal_document,
        int $line_number,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $item = $fiscal_document->items()
            ->where('line_number', $line_number)
            ->firstOrFail();

        $validated = $request->validated();
        $createRule = (bool) ($validated['create_rule'] ?? false);

        $ruleIdentity = $createRule ? $this->ruleIdentity($item) : null;

        if ($createRule && $ruleIdentity === null) {
            return ProblemDetails::validation([
                'create_rule' => ['La línea no tiene código principal ni descripción para crear una regla.'],
            ]);
        }

        try {
            $updated = $this->confirm->handle(
                $fiscal_document,
                $line_number,
                (string) $validated['iva_nature'],
                isset($validated['note']) ? (string) $validated['note'] : null,
                $user,
            );
        } catch (DeclarationLifecycleViolation $exception) {
            return ProblemDetails::conflict('period-locked', $exception->getMessage());
        } catch (InvalidArgumentException $exception) {
            return ProblemDetails::validation(['iva_nature' => [$exception->getMessage()]]);
        }

        $rule = null;
        $ruleCreated = false;
        $ruleApplied = 0;

        if ($createRule && $ruleIdentity !== null) {
            $direction = $fiscal_document->document_type->tradeDirection($fiscal_document->direction);
            $saved = $this->saveRule->handle([
                'direction' => $direction,
                'match_type' => $ruleIdentity['match_type'],
                'pattern' => $ruleIdentity['pattern'],
                'iva_nature' => $updated->iva_nature,
            ], $user);

            $rule = $saved->rule;
            $ruleCreated = $saved->created;
            $ruleApplied = $this->applyRules->forRule($rule, $user)->applied;
        }

        return response()->json([
            'data' => new FiscalDocumentItemResource($updated->load([
                'expenseCategory',
                'classification',
                'taxes',
                'ivaNatureReviewer',
                'ivaNatureRule',
            ])),
            'meta' => [
                'iva_nature_rule' => $rule === null ? null : new IvaNatureRuleResource($rule->load('creator')),
                'rule_created' => $ruleCreated,
                'rule_applied' => $ruleApplied,
            ],
        ]);
    }

    public function destroy(
        Request $request,
        FiscalDocument $fiscal_document,
        int $line_number,
    ): JsonResponse {
        Gate::authorize('update', $fiscal_document);

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $reverted = $this->revert->handle($fiscal_document, $line_number, $user);
        } catch (DeclarationLifecycleViolation $exception) {
            return ProblemDetails::conflict('period-locked', $exception->getMessage());
        }

        return response()->json([
            'data' => new FiscalDocumentItemResource($reverted->load([
                'expenseCategory',
                'classification',
                'taxes',
                'ivaNatureReviewer',
                'ivaNatureRule',
            ])),
        ]);
    }

    public function bulk(
        BulkConfirmFiscalDocumentItemIvaNatureRequest $request,
        FiscalDocument $fiscal_document,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validated();

        /** @var list<array{line_number: int, iva_nature: string}> $rows */
        $rows = array_map(
            static fn (array $row): array => [
                'line_number' => (int) $row['line_number'],
                'iva_nature' => (string) $row['iva_nature'],
            ],
            (array) $validated['items'],
        );

        try {
            $result = $this->bulkConfirm->handle(
                $fiscal_document,
                $rows,
                isset($validated['note']) ? (string) $validated['note'] : null,
                $user,
            );
        } catch (DeclarationLifecycleViolation $exception) {
            return ProblemDetails::conflict('period-locked', $exception->getMessage());
        }

        return response()->json([
            'data' => [
                'updated' => $result->updated,
                'failed' => $result->failed,
            ],
        ]);
    }

    /**
     * @return array{match_type: IvaNatureMatchType, pattern: string}|null
     */
    private function ruleIdentity(FiscalDocumentItem $item): ?array
    {
        $mainCode = trim((string) ($item->main_code ?? ''));

        if ($mainCode !== '') {
            return [
                'match_type' => IvaNatureMatchType::MainCode,
                'pattern' => $mainCode,
            ];
        }

        $description = trim((string) ($item->normalized_description ?? ''));

        if ($description === '') {
            return null;
        }

        return [
            'match_type' => IvaNatureMatchType::Description,
            'pattern' => $description,
        ];
    }
}
