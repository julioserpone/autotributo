<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Data\SriIssuedPeriodBatch;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Exceptions\SriRobotObjectNotFound;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Sri\Parsers\SriIssuedReportParser;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final readonly class ParseSriIssuedRun
{
    private string $environment;

    public function __construct(
        private SriRobotObjectStore $store,
        private SriIssuedReportParser $parser,
        string $environment,
    ) {
        $this->environment = strtolower(trim($environment));
    }

    /**
     * @return array{run: SriSyncRun, batches: list<SriIssuedPeriodBatch>}
     */
    public function handle(SriSyncRun $run): array
    {
        if ($run->flow !== SriSyncFlow::Issued || $run->status !== SriSyncRunStatus::Parsing) {
            return ['run' => $run, 'batches' => []];
        }

        $company = $run->company()->firstOrFail();
        $ridePaths = $this->ridePaths($run);
        $reports = $run->files()
            ->whereIn('status', [SriSyncRunFileStatus::Available, SriSyncRunFileStatus::Processed])
            ->whereNotNull('document_type')
            ->where('s3_key', 'like', '%.txt')
            ->orderBy('s3_key')
            ->get();

        $batches = [];
        $found = 0;
        $inconsistent = false;

        foreach ($reports as $file) {
            $type = $file->document_type;

            if (! $type instanceof SriDocumentType || ! is_string($file->s3_key)) {
                $found++;
                $inconsistent = true;

                continue;
            }

            $identity = $this->reportIdentity($file->s3_key, $type);

            if ($identity === null || ! in_array($type->value, $run->document_types ?? [], true)) {
                $this->mark($file, SriSyncRunFileStatus::Invalid, 'El TXT no corresponde al flujo, tipo o período del run.', 'invalid_report');
                $found++;
                $inconsistent = true;

                continue;
            }

            [$period, $status] = $identity;
            $path = new SriRobotObjectPath($this->environment, (string) $company->ruc, $period);
            $keysPath = $path->accessKeys($type, SriSyncFlow::Issued, $status);
            $keysFile = $run->files()->where('s3_key', $keysPath)->first();

            try {
                $contents = $this->store->read($file->s3_key);
                $keysContents = $keysFile instanceof SriSyncRunFile
                    ? $this->store->read($keysPath)
                    : throw new SriRobotObjectNotFound($keysPath);
                $index = json_decode($keysContents, true, flags: JSON_THROW_ON_ERROR);
            } catch (SriRobotObjectNotFound) {
                // Los archivos se reconcilian por separado: que falte el índice
                // de un tipo no descarta los demás TXT válidos del período.
                $this->mark($file, SriSyncRunFileStatus::Missing, 'Falta el TXT o el JSON de claves emitidas.', 'missing_issued_file');
                $found++;
                $inconsistent = true;

                continue;
            } catch (Throwable $exception) {
                report($exception);
                $this->mark($file, SriSyncRunFileStatus::Invalid, 'No se pudo leer el índice de claves emitidas.', 'invalid_access_keys');
                $found++;
                $inconsistent = true;

                continue;
            }

            $keys = is_array($index) ? ($index['clavesAcceso'] ?? null) : null;
            $total = is_array($index) ? ($index['total'] ?? null) : null;
            $checks = [
                'object' => is_array($index),
                'keys' => is_array($keys) && array_is_list($keys),
                'key_values' => is_array($keys) && array_reduce(
                    $keys,
                    static fn (bool $valid, mixed $key): bool => $valid && is_string($key),
                    true,
                ),
                'total' => is_array($keys) && $total === count($keys),
                'flow' => is_array($index) && ($index['flujo'] ?? null) === 'emitidos',
                'environment' => is_array($index) && ($index['ambiente'] ?? null) === $this->environment,
                'ruc' => is_array($index) && ($index['ruc'] ?? null) === $company->ruc,
                'period' => is_array($index) && ($index['periodo'] ?? null) === $period,
                'type' => is_array($index) && ($index['tipo'] ?? null) === $type->value,
                'status' => is_array($index) && ($index['estado'] ?? null) === $status->value,
                'report_file' => is_array($index) && ($index['archivo'] ?? null) === basename($file->s3_key),
            ];
            $matchesIndex = ! in_array(false, $checks, true);

            if (! $matchesIndex) {
                Log::warning('índice de claves emitidas inconsistente', [
                    'run_id' => $run->id,
                    'failed_checks' => array_keys(array_filter($checks, static fn (bool $valid): bool => ! $valid)),
                ]);
                $this->mark($file, SriSyncRunFileStatus::Invalid, 'El JSON de claves no coincide con el reporte emitido.', 'invalid_access_keys');
                $this->mark($keysFile, SriSyncRunFileStatus::Invalid, 'El JSON de claves no coincide con el reporte emitido.', 'invalid_access_keys');
                $found += max(1, is_int($total) ? $total : 1);
                $inconsistent = true;

                continue;
            }

            $this->mark($keysFile, SriSyncRunFileStatus::Processed);
            $listedKeys = $keys;
            $found += count($listedKeys);
            try {
                $batch = $this->parser->parse(
                    contents: $contents,
                    period: $period,
                    companyRuc: (string) $company->ruc,
                    type: $type,
                    status: $status,
                    listedKeys: $listedKeys,
                    ridePaths: $ridePaths,
                );
            } catch (InvalidArgumentException $exception) {
                $this->mark($file, SriSyncRunFileStatus::Invalid, 'El TXT emitido no tiene un formato válido.', 'invalid_report');
                report($exception);
                $inconsistent = true;

                continue;
            }

            $this->recordUnparsedKeys($run, $path, $type, $status, $listedKeys, $batch->rows);

            if (! $batch->isConsistent()) {
                $inconsistent = true;
                $file->error_message = 'El reporte y el índice de claves emitidas no coinciden completamente.';
            }

            $this->mark($file, SriSyncRunFileStatus::Processed, $file->error_message);
            $batches[] = $batch;
        }

        $totals = $run->totals ?? [];
        $totals['found'] = $found;
        $run->totals = $totals;

        if ($inconsistent) {
            $run->error_code = 'incomplete_package';
            $run->error_message = 'El paquete emitido contiene reportes o claves inconsistentes.';
        } else {
            $run->error_code = null;
            $run->error_message = null;
        }

        $run->save();

        return ['run' => $run->refresh(), 'batches' => $batches];
    }

    /**
     * Registra como fallidas las claves del índice que no produjeron una fila
     * validada del TXT, para que el cierre no las confunda con trabajo ausente.
     *
     * @param  list<string>  $listedKeys
     * @param  list<SriIssuedReportRow>  $rows
     */
    private function recordUnparsedKeys(
        SriSyncRun $run,
        SriRobotObjectPath $path,
        SriDocumentType $type,
        SriIssuedStatus $status,
        array $listedKeys,
        array $rows,
    ): void {
        $parsedKeys = array_fill_keys(
            array_map(static fn (SriIssuedReportRow $row): string => $row->accessKey, $rows),
            true,
        );

        foreach (array_unique($listedKeys) as $accessKey) {
            if (isset($parsedKeys[$accessKey])) {
                continue;
            }

            $fileKey = preg_match('/^\d{49}$/', $accessKey) === 1
                ? $accessKey
                : 'invalid-'.hash('sha256', $accessKey);
            $key = $path->directory().'/emitidas-importadas/'
                .$type->slug().'/'.$status->slug().'/'.$fileKey.'.json';

            SriSyncRunFile::query()->updateOrCreate(
                ['run_id' => $run->id, 's3_key' => $key],
                [
                    'file_name' => basename($key),
                    'document_type' => $type,
                    'status' => SriSyncRunFileStatus::Invalid,
                    'error_code' => 'invalid_issued_report_row',
                    'error_message' => 'El comprobante no pudo validarse contra el TXT y su índice.',
                    'import_outcome' => null,
                    'source' => null,
                    'processed_at' => now(),
                ],
            );
        }
    }

    /**
     * @return array<string, string>
     */
    private function ridePaths(SriSyncRun $run): array
    {
        $paths = [];
        $files = $run->files()
            ->whereIn('status', [SriSyncRunFileStatus::Available, SriSyncRunFileStatus::Processed])
            ->where('s3_key', 'like', '%.pdf')
            ->get();

        foreach ($files as $file) {
            if (is_string($file->s3_key)) {
                $paths[pathinfo($file->s3_key, PATHINFO_FILENAME)] = $file->s3_key;
            }
        }

        return $paths;
    }

    /**
     * @return array{string, SriIssuedStatus}|null
     */
    private function reportIdentity(string $key, SriDocumentType $type): ?array
    {
        $pattern = '/\/'.preg_quote($type->slug(), '/')
            .'-emitidas-(\d{4}-(?:0[1-9]|1[0-2]))-(autorizados|no-autorizados|por-procesar)\.txt$/';

        if (preg_match($pattern, $key, $matches) !== 1) {
            return null;
        }

        $status = match ($matches[2]) {
            'autorizados' => SriIssuedStatus::Authorized,
            'no-autorizados' => SriIssuedStatus::NotAuthorized,
            'por-procesar' => SriIssuedStatus::Processing,
            default => null,
        };

        return $status === null ? null : [$matches[1], $status];
    }

    private function mark(
        SriSyncRunFile $file,
        SriSyncRunFileStatus $status,
        ?string $reason = null,
        ?string $errorCode = null,
    ): void {
        $file->status = $status;
        $file->error_message = $reason;
        $file->error_code = $errorCode;
        $file->processed_at = now();
        $file->save();
    }
}
