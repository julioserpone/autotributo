<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Support\FiscalPeriodGuard;
use App\Domain\FiscalDocuments\Data\BulkIvaNatureResult;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Confirma en lote la naturaleza IVA de varias líneas de un comprobante.
 *
 * El lote es parcial: una línea inexistente o un fallo de fila no revierte las
 * anteriores. El período cerrado se rechaza antes de procesar cualquier línea.
 */
final readonly class BulkConfirmItemIvaNatures
{
    public function __construct(
        private ConfirmFiscalDocumentItemIvaNature $confirm,
        private FiscalPeriodGuard $guard,
    ) {}

    /**
     * @param  list<array{line_number: int, iva_nature: string}>  $rows
     */
    public function handle(FiscalDocument $document, array $rows, ?string $note, User $actor): BulkIvaNatureResult
    {
        $company = Company::query()->findOrFail($document->company_id);
        $this->guard->assertEditable($company, $document->issue_date);

        $lineNumbers = array_map(static fn (array $row): int => $row['line_number'], $rows);
        $found = FiscalDocumentItem::query()
            ->where('fiscal_document_id', $document->id)
            ->whereIn('line_number', $lineNumbers)
            ->get()
            ->keyBy('line_number');

        $updated = 0;
        /** @var list<array{id: int, reason: string}> $failed */
        $failed = [];

        foreach ($rows as $row) {
            $lineNumber = $row['line_number'];
            $item = $found->get($lineNumber);

            if (! $item instanceof FiscalDocumentItem) {
                $failed[] = ['id' => $lineNumber, 'reason' => 'not_found'];

                continue;
            }

            try {
                $this->confirm->handle($document, $lineNumber, $row['iva_nature'], $note, $actor, recompute: false);
                $updated++;
            } catch (Throwable $exception) {
                Log::warning('fiscal_document_item.iva_nature_bulk_failed', [
                    'tenant_id' => $document->tenant_id,
                    'fiscal_document_id' => $document->id,
                    'line_number' => $lineNumber,
                    'reason' => $exception::class,
                ]);

                $failed[] = ['id' => $lineNumber, 'reason' => 'confirm_failed'];
            }
        }

        if ($updated > 0) {
            $this->confirm->refreshFor($document);
        }

        return new BulkIvaNatureResult(updated: $updated, failed: $failed);
    }
}
