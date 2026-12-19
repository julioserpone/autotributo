<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Classification\Actions\ClassifyFiscalDocumentItems;
use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Actions\ApplyIvaNatureRules;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentRelation;
use App\Domain\Sri\Data\SriFiscalDocumentData;
use App\Domain\Sri\Data\SriFiscalDocumentItemData;
use App\Domain\Sri\Data\SriFiscalDocumentTaxData;
use App\Domain\Sri\Data\SriImportResult;
use App\Domain\Sri\Data\SriRetentionData;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Sri\Models\SriSyncRun;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Persiste un comprobante de forma idempotente.
 *
 * La identidad es `(tenant_id, company_id, access_key)`. El resultado depende
 * de la huella del XML:
 *
 * | Situación | Resultado |
 * |---|---|
 * | No existe | `created`, con todos los hijos |
 * | Existe y el `xml_sha256` coincide | `skipped`, no se escribe nada |
 * | Existe y el `xml_sha256` difiere | `updated`, los hijos se reemplazan |
 *
 * `first_seen_at` conserva el primer run que vio el comprobante;
 * `sync_run_id` y `updated_or_created_at` apuntan al último que lo tocó.
 * Cada comprobante se escribe en su propia transacción: un XML con hijos
 * inválidos no deja el comprobante a medias.
 */
final readonly class PersistSriFiscalDocument
{
    public function __construct(
        private ClassifyFiscalDocumentItems $classifyItems,
        private ApplyIvaNatureRules $applyIvaNatureRules,
    ) {}

    public function handle(
        Company $company,
        SriFiscalDocumentData $data,
        string $xml,
        ?SriSyncRun $run = null,
        string $source = FiscalDocument::SOURCE_SRI_ROBOT,
        bool $force = false,
        ?string $ridePath = null,
    ): SriImportResult {
        $checksum = hash('sha256', $xml);
        $now = now();

        $result = DB::transaction(function () use ($company, $data, $xml, $checksum, $run, $source, $now, $force, $ridePath): SriImportResult {
            $fiscal_document = FiscalDocument::query()
                ->where('company_id', $company->id)
                ->where('access_key', $data->accessKey)
                ->first();

            if ($fiscal_document !== null && $fiscal_document->xml_sha256 === $checksum && ! ($force || ($run instanceof SriSyncRun && $run->force))) {
                $changed = false;

                if ($ridePath !== null && $fiscal_document->ride_path !== $ridePath) {
                    $fiscal_document->ride_path = $ridePath;
                    $changed = true;
                }

                // Un XML idéntico puede corresponder a datos derivados que antes
                // no se leían (p. ej. el receptor de una retención, que el lector
                // tomaba de `identificacionComprador`). Reimportar completa esos
                // campos aunque el checksum no cambie.
                $receiverRuc = $data->receiverRuc === '' ? null : $data->receiverRuc;
                $receiverName = $data->receiverName === '' ? null : $data->receiverName;

                if ($receiverRuc !== null && $fiscal_document->receiver_ruc !== $receiverRuc) {
                    $fiscal_document->receiver_ruc = $receiverRuc;
                    $fiscal_document->receiver_name = $receiverName;
                    $changed = true;
                }

                if (! $changed) {
                    return new SriImportResult($fiscal_document, SriImportOutcome::Skipped);
                }

                if ($run !== null) {
                    $fiscal_document->sync_run_id = $run->id;
                }

                $fiscal_document->updated_or_created_at = $now;
                $fiscal_document->save();

                return new SriImportResult($fiscal_document, SriImportOutcome::Updated);
            }

            $isNew = $fiscal_document === null;
            $fiscal_document ??= new FiscalDocument;

            $fiscal_document->fill([
                'company_id' => $company->id,
                'document_type' => $data->documentType,
                'access_key' => $data->accessKey,
                'authorization_number' => $data->authorizationNumber === '' ? null : $data->authorizationNumber,
                'establishment' => $data->establishment,
                'emission_point' => $data->emissionPoint,
                'sequential' => $data->sequential,
                'issue_date' => $data->issueDate,
                'authorization_date' => $data->authorizationDate,
                'status' => FiscalDocument::STATUS_AUTHORIZED,
                'environment' => $data->environment,
                'direction' => $data->issuerRuc === $company->ruc
                    ? FiscalDocument::DIRECTION_ISSUED
                    : FiscalDocument::DIRECTION_RECEIVED,
                'issuer_ruc' => $this->issuerRuc($data),
                'issuer_name' => $data->issuerName,
                'receiver_ruc' => $data->receiverRuc === '' ? null : $data->receiverRuc,
                'receiver_name' => $data->receiverName === '' ? null : $data->receiverName,
                'subtotal_cents' => $data->subtotalCents,
                'discount_cents' => $data->discountCents,
                'tax_cents' => $data->taxCents,
                'ice_cents' => $data->iceCents,
                'irbpnr_cents' => $data->irbpnrCents,
                'tip_cents' => $data->tipCents,
                'total_cents' => $data->totalCents,
                'currency' => $data->currency,
                'xml_path' => $this->xmlPath($company, $data),
                'xml_sha256' => $checksum,
                'xml_size' => strlen($xml),
                'ride_path' => $ridePath ?? $fiscal_document->ride_path,
                'raw' => null,
                'source' => $source,
                'totals_mismatch' => $data->totalsMismatch(),
                'first_seen_at' => $isNew ? $now : $fiscal_document->first_seen_at,
                'updated_or_created_at' => $now,
                'sync_run_id' => $run?->id,
            ]);

            $fiscal_document->save();

            /** @var array<string, array<string, mixed>> $preservedNatures */
            $preservedNatures = [];

            if (! $isNew) {
                // F5-09c: las líneas se recrean al reimportar, pero la
                // naturaleza IVA confirmada es trabajo humano y se preserva
                // por identidad de línea (número, código principal y texto
                // normalizado), no por id de fila.
                $preservedNatures = $this->snapshotIvaNatures($fiscal_document);
                $fiscal_document->items()->delete();
                $fiscal_document->taxes()->delete();
                $fiscal_document->retentions()->delete();
                $fiscal_document->payments()->delete();
                $fiscal_document->relatedDocuments()->delete();
            }

            $this->storeChildren($fiscal_document, $data);

            if ($preservedNatures !== []) {
                $this->restoreIvaNatures($fiscal_document, $preservedNatures);
            }

            return new SriImportResult(
                $fiscal_document,
                $isNew ? SriImportOutcome::Created : SriImportOutcome::Updated,
            );
        });

        // La clasificación es un valor añadido: si falla, el comprobante ya
        // quedó persistido y el ítem sigue `pending` para revisión manual.
        if ($result->outcome !== SriImportOutcome::Skipped) {
            try {
                $this->classifyItems->handle($result->fiscal_document);
            } catch (Throwable $exception) {
                report($exception);
            }

            // Las reglas de naturaleza IVA son criterio explícito del contador:
            // se aplican a líneas pendientes; un fallo no revierte la
            // importación ni la deja sin las líneas ya persistidas.
            try {
                $this->applyIvaNatureRules->forDocument($result->fiscal_document);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $result;
    }

    /**
     * RUC del emisor sin espacios ni guiones.
     *
     * Algunos emisores publican el RUC formateado (`0990858322 001`), y ese
     * texto llegaba tal cual al comprobante y a la detección de riesgos, que lo
     * reportaba como inválido aunque el número fuese correcto.
     */
    private function issuerRuc(SriFiscalDocumentData $data): string
    {
        return (string) preg_replace('/\D+/', '', $data->issuerRuc);
    }

    /**
     * Clave S3 lógica del XML: `{ambiente}/{ruc}/{periodo}/{clave}.xml`.
     *
     * F2-08 aún no escribe el XML en el bucket; se guarda la ruta prevista para
     * que el objeto y la fila no se desincronicen cuando se implemente.
     */
    private function xmlPath(Company $company, SriFiscalDocumentData $data): string
    {
        return sprintf(
            '%s/%s/%s/%s.xml',
            $data->environment,
            $company->ruc,
            substr($data->issueDate, 0, 7),
            $data->accessKey,
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function snapshotIvaNatures(FiscalDocument $fiscal_document): array
    {
        /** @var array<string, array<string, mixed>> $snapshot */
        $snapshot = [];

        $items = $fiscal_document->items()
            ->where('iva_nature_status', 'confirmed')
            ->whereNotNull('iva_nature')
            ->get();

        foreach ($items as $item) {
            $snapshot[$this->ivaNatureKey(
                (int) $item->line_number,
                (string) ($item->main_code ?? ''),
                (string) $item->normalized_description,
            )] = [
                'iva_nature' => $item->iva_nature,
                'iva_nature_status' => $item->iva_nature_status,
                'iva_nature_source' => $item->iva_nature_source,
                'iva_nature_rule_id' => $item->iva_nature_rule_id,
                'iva_nature_note' => $item->iva_nature_note,
                'iva_nature_reviewed_by' => $item->iva_nature_reviewed_by,
                'iva_nature_reviewed_at' => $item->iva_nature_reviewed_at,
            ];
        }

        return $snapshot;
    }

    /**
     * @param  array<string, array<string, mixed>>  $snapshot
     */
    private function restoreIvaNatures(FiscalDocument $fiscal_document, array $snapshot): void
    {
        $items = $fiscal_document->items()->get();

        foreach ($items as $item) {
            $key = $this->ivaNatureKey(
                (int) $item->line_number,
                (string) ($item->main_code ?? ''),
                (string) $item->normalized_description,
            );

            if (! isset($snapshot[$key])) {
                continue;
            }

            $item->forceFill($snapshot[$key])->save();
        }
    }

    private function ivaNatureKey(int $lineNumber, string $mainCode, string $normalizedDescription): string
    {
        return $lineNumber.'|'.$mainCode.'|'.$normalizedDescription;
    }

    private function storeChildren(FiscalDocument $fiscal_document, SriFiscalDocumentData $data): void
    {
        foreach ($data->items as $item) {
            $persistedItem = $fiscal_document->items()->create($this->itemAttributes($fiscal_document, $item));

            foreach ($item->taxes as $tax) {
                $persistedItem->taxes()->create([
                    'tenant_id' => $fiscal_document->tenant_id,
                    'tax_code' => $tax->taxCode,
                    'sri_percentage_code' => $tax->sriPercentageCode,
                    'rate' => $tax->rate,
                    'base_cents' => $tax->baseCents,
                    'amount_cents' => $tax->amountCents,
                ]);
            }
        }

        foreach ($data->taxes as $tax) {
            $fiscal_document->taxes()->create($this->taxAttributes($fiscal_document, $tax));
        }

        foreach ($data->retentions as $retention) {
            $fiscal_document->retentions()->create($this->retentionAttributes($fiscal_document, $retention));
        }

        foreach ($data->payments as $payment) {
            $fiscal_document->payments()->create([
                'tenant_id' => $fiscal_document->tenant_id,
                'payment_method' => $payment->paymentMethod,
                'total_cents' => $payment->totalCents,
                'term_days' => $payment->termDays,
                'due_date' => $payment->dueDate,
            ]);
        }

        $this->storeRelatedDocuments($fiscal_document, $data);
    }

    /**
     * F5-09d: guarda la relación de una nota de crédito/débito con el documento
     * que modifica. Una nota sin `numDocModificado` no deja fila: la falta de
     * relación es un dato, no un error; el 104 la tratará como ajuste sin
     * tarjeta.
     */
    private function storeRelatedDocuments(FiscalDocument $fiscal_document, SriFiscalDocumentData $data): void
    {
        if (! $data->isAdjustment() || $data->relatedAccessKeys === []) {
            return;
        }

        $relationType = $data->documentType === SriDocumentType::CreditNote
            ? FiscalDocumentRelation::TYPE_CREDIT_NOTE
            : FiscalDocumentRelation::TYPE_DEBIT_NOTE;

        foreach (array_unique($data->relatedAccessKeys) as $relatedAccessKey) {
            $fiscal_document->relatedDocuments()->create([
                'tenant_id' => $fiscal_document->tenant_id,
                'related_access_key' => $relatedAccessKey,
                'relation_type' => $relationType,
                'reason' => $data->reason,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function itemAttributes(FiscalDocument $fiscal_document, SriFiscalDocumentItemData $item): array
    {
        return [
            'tenant_id' => $fiscal_document->tenant_id,
            'line_number' => $item->lineNumber,
            'main_code' => $item->mainCode,
            'auxiliary_code' => $item->auxiliaryCode,
            'description' => $item->description,
            'normalized_description' => $item->normalizedDescription,
            'quantity' => $item->quantity,
            'unit_price' => $item->unitPrice,
            'discount' => $item->discount,
            'subtotal_cents' => $item->subtotalCents,
            'total_cents' => $item->totalCents,
            'classification_status' => 'pending',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function taxAttributes(FiscalDocument $fiscal_document, SriFiscalDocumentTaxData $tax): array
    {
        return [
            'tenant_id' => $fiscal_document->tenant_id,
            'tax_code' => $tax->taxCode,
            'sri_percentage_code' => $tax->sriPercentageCode,
            'rate' => $tax->rate,
            'base_cents' => $tax->baseCents,
            'amount_cents' => $tax->amountCents,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function retentionAttributes(FiscalDocument $fiscal_document, SriRetentionData $retention): array
    {
        return [
            'tenant_id' => $fiscal_document->tenant_id,
            'tax_type' => $retention->taxType,
            'retention_code' => $retention->retentionCode,
            'base_cents' => $retention->baseCents,
            'rate' => $retention->rate,
            'amount_cents' => $retention->amountCents,
            'support_document_type' => $retention->supportDocumentType === ''
                ? null
                : $retention->supportDocumentType,
            'document_number' => $retention->supportDocumentNumber === ''
                ? null
                : $retention->supportDocumentNumber,
            'support_document_date' => $retention->supportDocumentDate === ''
                ? null
                : $retention->supportDocumentDate,
        ];
    }
}
