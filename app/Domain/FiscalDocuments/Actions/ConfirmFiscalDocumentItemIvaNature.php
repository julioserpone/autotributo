<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ComputePeriodAggregates;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Support\FiscalPeriodGuard;
use App\Domain\FiscalDocuments\Enums\IvaNatureCatalog;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Confirma explícitamente la naturaleza IVA de una línea (F5-09c).
 *
 * Solo una persona con permiso de revisión puede confirmar el valor; el
 * código de tarifa del XML no lo determina. Cada cambio deja auditoría con el
 * valor anterior y el nuevo, y recalcula los agregados de los períodos
 * abiertos que cubren la fecha de emisión.
 */
final readonly class ConfirmFiscalDocumentItemIvaNature
{
    public function __construct(
        private FiscalPeriodGuard $guard,
        private RecordAudit $audit,
        private ComputePeriodAggregates $compute,
    ) {}

    public function handle(
        FiscalDocument $document,
        int $lineNumber,
        string $nature,
        ?string $note,
        User $actor,
        bool $recompute = true,
    ): FiscalDocumentItem {
        $company = Company::query()->findOrFail($document->company_id);
        $direction = $document->document_type->tradeDirection($document->direction);

        if (! IvaNatureCatalog::isValidFor($direction, $nature)) {
            throw new InvalidArgumentException('La naturaleza IVA no corresponde a la dirección del comprobante.');
        }

        $this->guard->assertEditable($company, $document->issue_date);

        $item = DB::transaction(function () use ($document, $lineNumber, $nature, $note, $actor): FiscalDocumentItem {
            $item = FiscalDocumentItem::query()
                ->where('fiscal_document_id', $document->id)
                ->where('line_number', $lineNumber)
                ->lockForUpdate()
                ->firstOrFail();

            $previousNature = $item->iva_nature;
            $previousStatus = $item->iva_nature_status;

            $item->forceFill([
                'iva_nature' => $nature,
                'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_CONFIRMED,
                'iva_nature_note' => $note === null || trim($note) === '' ? null : trim($note),
                'iva_nature_reviewed_by' => $actor->getKey(),
                'iva_nature_reviewed_at' => now(),
            ])->save();

            $this->audit->handle(
                'fiscal_document_item.iva_nature_confirmed',
                $item,
                [
                    'iva_nature' => $previousNature,
                    'iva_nature_status' => $previousStatus,
                ],
                [
                    'iva_nature' => $nature,
                    'iva_nature_status' => FiscalDocumentItem::IVA_NATURE_CONFIRMED,
                    'iva_nature_note' => $item->iva_nature_note,
                ],
                $actor->getKey(),
            );

            return $item->refresh();
        });

        if ($recompute) {
            $this->refreshFor($document);
        }

        return $item;
    }

    /**
     * Recalcula los agregados de los períodos existentes que cubren el
     * comprobante, sin crear períodos nuevos desde una captura de línea.
     */
    public function refreshFor(FiscalDocument $document): void
    {
        $company = Company::query()->find($document->company_id);

        if (! $company instanceof Company) {
            return;
        }

        $date = $document->issue_date->toDateString();

        $periods = FiscalPeriod::query()
            ->where('company_id', $company->id)
            ->get()
            ->filter(static fn (FiscalPeriod $period): bool => $period->containsDate($date));

        foreach ($periods as $period) {
            $this->compute->attempt($company, (int) $period->year, (int) $period->month, $period->kind());
        }
    }
}
