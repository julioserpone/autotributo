<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class CreateSriIssuedImportRecovery
{
    public function handle(SriSyncRun $source, bool $refresh = false): SriSyncRun
    {
        $refreshable = $refresh
            && $source->status === SriSyncRunStatus::Completed
            && $source->flow === SriSyncFlow::Issued;
        $retryable = $refreshable
            || ($source->status === SriSyncRunStatus::Failed && $source->error_code === 'import_failed')
            || ($source->status === SriSyncRunStatus::Partial && $source->error_code === 'partial_import');

        if (! $retryable || $source->flow !== SriSyncFlow::Issued) {
            throw new InvalidArgumentException('Solo se pueden recuperar runs emitidos fallidos o parciales; use --refresh para reimportar un run completado.');
        }

        $totals = $source->totals ?? [];
        $failedCount = (int) ($totals['failed'] ?? 0);

        if (! $refreshable && $failedCount === 0) {
            throw new InvalidArgumentException('El run no tiene comprobantes fallidos para recuperar.');
        }

        $idempotencyKey = ($refreshable ? 'refresh-issued-import-' : 'retry-issued-import-').$source->id;
        $existing = SriSyncRun::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing instanceof SriSyncRun) {
            return $existing;
        }

        $failedFiles = $source->files()
            ->where('s3_key', 'like', '%/emitidas-importadas/%')
            ->whereNotNull('error_code')
            ->whereNotNull('document_type')
            ->get();
        $failedTypes = $failedFiles
            ->map(static fn (SriSyncRunFile $file): ?string => $file->document_type?->value)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $allFailuresRecorded = $failedFiles->count() >= $failedCount;
        $documentTypes = $refreshable
            ? ($source->document_types ?? [])
            : ($allFailuresRecorded && $failedTypes !== []
                ? $failedTypes
                : ($source->document_types ?? []));

        $files = $source->files()
            ->whereIn('status', [SriSyncRunFileStatus::Available, SriSyncRunFileStatus::Processed])
            ->where('s3_key', 'not like', '%/emitidas-importadas/%')
            ->get();
        $files = $files->filter(
            static fn (SriSyncRunFile $file): bool => $file->file_name === 'manifest.json'
                || in_array($file->document_type?->value, $documentTypes, true),
        )->values();

        $hasManifest = $files->contains(
            static fn (SriSyncRunFile $file): bool => $file->file_name === 'manifest.json',
        );
        $hasReport = $files->contains(
            static fn (SriSyncRunFile $file): bool => str_ends_with($file->file_name, '.txt'),
        );
        $hasKeyIndex = $files->contains(
            static fn (SriSyncRunFile $file): bool => str_ends_with($file->file_name, '-claves.json'),
        );

        if (! $hasManifest || ! $hasReport || ! $hasKeyIndex) {
            throw new InvalidArgumentException('El run no conserva el manifiesto, los TXT y los índices necesarios para reimportar desde S3.');
        }

        return DB::transaction(function () use (
            $source,
            $files,
            $idempotencyKey,
            $documentTypes,
            $failedCount,
            $allFailuresRecorded,
            $failedTypes,
            $refreshable,
        ): SriSyncRun {
            $existing = SriSyncRun::query()
                ->where('idempotency_key', $idempotencyKey)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof SriSyncRun) {
                return $existing;
            }

            $retry = SriSyncRun::query()->create([
                'tenant_id' => $source->tenant_id,
                'company_id' => $source->company_id,
                'requested_by' => $source->requested_by,
                'status' => SriSyncRunStatus::Parsing,
                'date_from' => $source->date_from,
                'date_to' => $source->date_to,
                'periods' => $source->periods,
                'document_types' => $documentTypes,
                'flow' => $source->flow,
                'issued_states' => $source->issued_states,
                'idempotency_key' => $idempotencyKey,
                'force' => $source->force,
                's3_prefix' => $source->s3_prefix,
                'manifest_generated_at' => $source->manifest_generated_at,
                'started_at' => now(),
                'totals' => [
                    'found' => $refreshable
                        ? (int) ($source->totals['found'] ?? 0)
                        : ($allFailuresRecorded && $failedTypes !== []
                            ? $failedCount
                            : (int) ($source->totals['found'] ?? 0)),
                    'imported' => 0,
                    'updated' => 0,
                    'skipped' => 0,
                    'failed' => 0,
                    'from_s3' => 0,
                    'from_sri' => 0,
                ],
            ]);

            foreach ($files as $file) {
                $retry->files()->create([
                    'tenant_id' => $source->tenant_id,
                    'file_name' => $file->file_name,
                    's3_key' => $file->s3_key,
                    'checksum' => $file->checksum,
                    'document_type' => $file->document_type?->value,
                    'status' => SriSyncRunFileStatus::Available,
                    'error_code' => null,
                    'error_message' => null,
                    'import_outcome' => null,
                    'source' => null,
                    'processed_at' => null,
                ]);
            }

            return $retry;
        });
    }
}
