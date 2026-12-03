<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Sri\Data\SriImportResult;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Data\SriRetentionData;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Sri\Models\SriSyncRun;
use Illuminate\Support\Facades\DB;

final readonly class PersistSriIssuedReportRow
{
    /**
     * @param  list<SriRetentionData>  $retentions
     */
    public function handle(
        Company $company,
        SriIssuedReportRow $row,
        ?SriSyncRun $run = null,
        array $retentions = [],
        string $source = FiscalDocument::SOURCE_SRI_REPORT,
    ): SriImportResult {
        $now = now();
        $totalCents = $row->totalCents;

        if ($row->documentType === SriDocumentType::Withholding && $retentions !== []) {
            $totalCents = array_sum(array_map(
                static fn (SriRetentionData $retention): int => $retention->amountCents,
                $retentions,
            ));
        }

        return DB::transaction(function () use ($company, $row, $run, $retentions, $source, $now, $totalCents): SriImportResult {
            $document = FiscalDocument::query()
                ->where('company_id', $company->id)
                ->where('access_key', $row->accessKey)
                ->lockForUpdate()
                ->first();

            if ($document instanceof FiscalDocument && $document->xml_sha256 !== null) {
                $ridePath = $row->ridePath ?? $document->ride_path;
                $changed = $document->ride_path !== $ridePath
                    || $document->status !== $row->status->documentStatus()
                    || $document->direction !== FiscalDocument::DIRECTION_ISSUED
                    || $document->issuer_ruc !== $company->ruc;

                if ($retentions !== [] && ! $document->retentions()->exists()) {
                    $this->storeRetentions($document, $retentions, []);
                    $changed = true;
                }

                if ($changed) {
                    $document->ride_path = $ridePath;
                    $document->status = $row->status->documentStatus();
                    $document->direction = FiscalDocument::DIRECTION_ISSUED;
                    $document->issuer_ruc = $company->ruc;
                    if ($run !== null) {
                        $document->sync_run_id = $run->id;
                    }
                    $document->updated_or_created_at = $now;
                    $document->save();
                }

                return new SriImportResult(
                    $document,
                    $changed ? SriImportOutcome::Updated : SriImportOutcome::Skipped,
                );
            }

            $isNew = $document === null;
            $document ??= new FiscalDocument;
            $reviewedLines = $this->reviewedLines($document);
            $retentionsMatch = $retentions === [] || $this->retentionsMatch($document, $retentions);
            $attributes = [
                'company_id' => $company->id,
                'document_type' => $row->documentType,
                'access_key' => $row->accessKey,
                'authorization_number' => null,
                'establishment' => $row->establishment,
                'emission_point' => $row->emissionPoint,
                'sequential' => $row->sequential,
                'issue_date' => $row->issueDate,
                'authorization_date' => $row->authorizationDate,
                'status' => $row->status->documentStatus(),
                'environment' => $row->environment,
                'direction' => FiscalDocument::DIRECTION_ISSUED,
                'issuer_ruc' => $company->ruc,
                'issuer_name' => $company->legal_name,
                'receiver_ruc' => null,
                'receiver_name' => null,
                'subtotal_cents' => $row->subtotalCents,
                'discount_cents' => 0,
                'tax_cents' => $row->taxCents,
                'ice_cents' => 0,
                'irbpnr_cents' => 0,
                'tip_cents' => 0,
                'total_cents' => $totalCents,
                'currency' => 'USD',
                'xml_path' => null,
                'xml_sha256' => null,
                'xml_size' => null,
                'ride_path' => $row->ridePath ?? $document->ride_path,
                'raw' => [
                    'source' => 'issued_report',
                    'portal_status' => $row->status->value,
                    'report' => $row->reportData,
                ],
                'source' => $source,
                'totals_mismatch' => false,
                'first_seen_at' => $isNew ? $now : $document->first_seen_at,
                'updated_or_created_at' => $now,
                'sync_run_id' => $run?->id,
            ];
            $sameSummary = ! $isNew
                && $document->document_type === $row->documentType
                && $document->issue_date?->toDateString() === $row->issueDate
                && $document->authorization_date?->toIso8601String() === $row->authorizationDate
                && $document->status === $row->status->documentStatus()
                && $document->environment === $row->environment
                && $document->direction === FiscalDocument::DIRECTION_ISSUED
                && $document->issuer_ruc === $company->ruc
                && $document->subtotal_cents === $row->subtotalCents
                && $document->tax_cents === $row->taxCents
                && $document->total_cents === $totalCents
                && $document->ride_path === ($row->ridePath ?? $document->ride_path)
                && $document->raw === $attributes['raw'];

            if ($sameSummary && $retentionsMatch && ! ($run !== null && $run->force)) {
                return new SriImportResult($document, SriImportOutcome::Skipped);
            }

            $document->fill($attributes);
            $document->save();

            if ($retentions !== [] && ! $retentionsMatch) {
                $document->retentions()->delete();
                $this->storeRetentions($document, $retentions, $reviewedLines);
            }

            return new SriImportResult(
                $document,
                $isNew ? SriImportOutcome::Created : SriImportOutcome::Updated,
            );
        });
    }

    /**
     * @param  list<SriRetentionData>  $retentions
     * @param  array<string, array{code: string, rate_id: int|null}>  $reviewedLines
     */
    private function storeRetentions(FiscalDocument $document, array $retentions, array $reviewedLines): void
    {
        foreach ($retentions as $retention) {
            $signature = $this->retentionSignature($retention);
            $reviewed = $reviewedLines[$signature] ?? null;
            $preserveReviewedCode = $retention->retentionCode === null && $reviewed !== null;
            $reviewedCodeMatches = $reviewed !== null && $retention->retentionCode === $reviewed['code'];
            $retentionRateId = $preserveReviewedCode || $reviewedCodeMatches
                ? $reviewed['rate_id']
                : null;

            $document->retentions()->create([
                'tenant_id' => $document->tenant_id,
                'tax_type' => $retention->taxType,
                'retention_code' => $retention->retentionCode
                    ?? ($reviewed['code'] ?? null),
                'base_cents' => $retention->baseCents,
                'rate' => $retention->rate,
                'amount_cents' => $retention->amountCents,
                'retention_rate_id' => $retentionRateId,
                'document_number' => $retention->supportDocumentNumber === ''
                    ? null
                    : $retention->supportDocumentNumber,
                'support_document_type' => $retention->supportDocumentType === ''
                    ? null
                    : $retention->supportDocumentType,
                'support_document_date' => $retention->supportDocumentDate === ''
                    ? null
                    : $retention->supportDocumentDate,
            ]);
        }
    }

    /**
     * @return array<string, array{code: string, rate_id: int|null}>
     */
    private function reviewedLines(FiscalDocument $document): array
    {
        $reviewed = [];

        foreach ($document->retentions()->whereNotNull('retention_code')->get() as $line) {
            $reviewed[$this->retentionSignature($line)] = [
                'code' => (string) $line->retention_code,
                'rate_id' => $line->retention_rate_id === null
                    ? null
                    : (int) $line->retention_rate_id,
            ];
        }

        return $reviewed;
    }

    /**
     * @param  list<SriRetentionData>  $retentions
     */
    private function retentionsMatch(FiscalDocument $document, array $retentions): bool
    {
        $existing = $document->retentions()->get()
            ->map(fn (RetentionLine $line): string => $this->retentionSignature($line))
            ->sort()
            ->values()
            ->all();
        $incoming = array_map(fn (SriRetentionData $line): string => $this->retentionSignature($line), $retentions);
        sort($incoming);

        return $existing === $incoming;
    }

    private function retentionSignature(SriRetentionData|RetentionLine $line): string
    {
        $rate = trim((string) $line->rate);

        if (str_contains($rate, '.')) {
            $rate = rtrim(rtrim($rate, '0'), '.');
        }

        if ($line instanceof SriRetentionData) {
            return implode('|', [
                $line->taxType,
                (string) $line->baseCents,
                $rate,
                (string) $line->amountCents,
                $line->supportDocumentType,
                $line->supportDocumentNumber,
                $line->supportDocumentDate,
            ]);
        }

        return implode('|', [
            (string) $line->tax_type,
            (string) $line->base_cents,
            $rate,
            (string) $line->amount_cents,
            (string) ($line->support_document_type ?? ''),
            (string) ($line->document_number ?? ''),
            $line->support_document_date?->toDateString() ?? '',
        ]);
    }
}
