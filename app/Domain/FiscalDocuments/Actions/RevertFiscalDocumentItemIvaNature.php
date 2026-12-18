<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Support\FiscalPeriodGuard;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Revierte a pendiente la naturaleza IVA confirmada de una línea (F5-09c).
 *
 * Deshace tanto una captura manual como la aplicación de una regla, dejando
 * auditoría con el valor anterior. Respeta el bloqueo de períodos cerrados y
 * recalcula los agregados de los períodos abiertos que cubren el comprobante.
 */
final readonly class RevertFiscalDocumentItemIvaNature
{
    public function __construct(
        private FiscalPeriodGuard $guard,
        private RecordAudit $audit,
        private RefreshFiscalPeriodsForDocuments $refresh,
    ) {}

    public function handle(
        FiscalDocument $document,
        int $lineNumber,
        User $actor,
        bool $recompute = true,
    ): FiscalDocumentItem {
        $company = Company::query()->findOrFail($document->company_id);
        $this->guard->assertEditable($company, $document->issue_date);

        $item = DB::transaction(function () use ($document, $lineNumber, $actor): FiscalDocumentItem {
            $item = FiscalDocumentItem::query()
                ->where('fiscal_document_id', $document->id)
                ->where('line_number', $lineNumber)
                ->lockForUpdate()
                ->firstOrFail();

            $previous = [
                'iva_nature' => $item->iva_nature,
                'iva_nature_status' => $item->iva_nature_status,
                'iva_nature_source' => $item->iva_nature_source,
                'iva_nature_rule_id' => $item->iva_nature_rule_id,
                'iva_nature_note' => $item->iva_nature_note,
            ];

            $item->forceFill([
                'iva_nature' => null,
                'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_PENDING,
                'iva_nature_source' => null,
                'iva_nature_rule_id' => null,
                'iva_nature_note' => null,
                'iva_nature_reviewed_by' => null,
                'iva_nature_reviewed_at' => null,
            ])->save();

            $this->audit->handle(
                'fiscal_document_item.iva_nature_reverted',
                $item,
                $previous,
                [
                    'iva_nature' => null,
                    'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_PENDING,
                ],
                $actor->getKey(),
            );

            return $item->refresh();
        });

        if ($recompute) {
            $this->refresh->handle([$document]);
        }

        return $item;
    }
}
