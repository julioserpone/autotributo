<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\FiscalDocuments\Actions\BulkConfirmItemIvaNatures;
use App\Domain\FiscalDocuments\Actions\ConfirmFiscalDocumentItemIvaNature;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Http\Controllers\Controller;
use App\Http\Requests\FiscalDocuments\BulkConfirmFiscalDocumentItemIvaNatureRequest;
use App\Http\Requests\FiscalDocuments\ConfirmFiscalDocumentItemIvaNatureRequest;
use App\Http\Resources\FiscalDocumentItemResource;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * Captura y revisión humana de la naturaleza IVA por línea (F5-09c).
 *
 * Requiere `fiscal_documents.review` (vía `update` del comprobante) y se
 * bloquea en períodos cerrados. La naturaleza no se infiere del código ATS.
 */
final class FiscalDocumentItemIvaNatureController extends Controller
{
    public function __construct(
        private readonly ConfirmFiscalDocumentItemIvaNature $confirm,
        private readonly BulkConfirmItemIvaNatures $bulkConfirm,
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

        return response()->json([
            'data' => new FiscalDocumentItemResource($updated->load([
                'expenseCategory',
                'classification',
                'taxes',
                'ivaNatureReviewer',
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
}
