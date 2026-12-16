<?php

declare(strict_types=1);

namespace App\Domain\Sri\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Sri\Contracts\SriAuthorizationGateway;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Data\AuthorizationQuery;
use App\Domain\Sri\Data\SriChunkImportResult;
use App\Domain\Sri\Data\SriImportResult;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Exceptions\SriRideRetentionParsingException;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Sri\Parsers\SriRideRetentionParser;
use Illuminate\Support\Carbon;
use Throwable;

final readonly class ImportSriIssuedRows
{
    public function __construct(
        private SriAuthorizationGateway $gateway,
        private SriFiscalDocumentParser $parser,
        private SriRobotObjectStore $store,
        private SriRideRetentionParser $rideParser,
        private PersistSriIssuedReportRow $persistReport,
        private PersistSriFiscalDocument $persistXml,
        private string $environment,
        private int $sriWindowDays = 15,
    ) {}

    /**
     * @param  list<SriIssuedReportRow>  $rows
     */
    public function handle(SriSyncRun $run, string $period, array $rows): SriChunkImportResult
    {
        $company = $run->company()->firstOrFail();
        $result = SriChunkImportResult::empty();
        $path = new SriRobotObjectPath($this->environment, (string) $company->ruc, $period);

        foreach ($rows as $row) {
            $source = 's3';

            try {
                $existing = $this->storedDocument($company, $row->accessKey);
                $reuseStored = $this->canReuseStoredXml($existing, $row);
                $repairStored = $existing instanceof FiscalDocument
                    && $existing->xml_sha256 !== null
                    && ! $reuseStored;

                if ($row->documentType === SriDocumentType::Withholding
                    && $row->status === SriIssuedStatus::Authorized) {
                    $import = $reuseStored
                        ? $this->persistReport->handle($company, $row, $run)
                        : $this->importFromSri($company, $row, $run, $repairStored);

                    if (! $reuseStored && $import !== null) {
                        $source = 'sri';
                    } elseif ($import === null) {
                        if ($row->ridePath === null) {
                            throw new SriRideRetentionParsingException(
                                'No se encontró un RIDE para completar los datos de retención.',
                            );
                        }

                        $retentions = $this->rideParser->parse(
                            $this->store->read($row->ridePath),
                            $row->accessKey,
                        );
                        $import = $this->persistReport->handle(
                            company: $company,
                            row: $row,
                            run: $run,
                            retentions: $retentions,
                            source: FiscalDocument::SOURCE_SRI_RIDE,
                        );
                        $source = 'ride';
                    }
                } else {
                    $import = $this->persistReport->handle($company, $row, $run);

                    if (! $reuseStored) {
                        $xmlImport = $this->importFromSri($company, $row, $run, $repairStored);

                        if ($xmlImport !== null) {
                            $import = $xmlImport;
                            $source = 'sri';
                        }
                    }
                }

                $this->recordOutcome($run, $path, $row, $import->outcome, $source);
                $result = $result->merge(new SriChunkImportResult(
                    found: 1,
                    imported: $import->outcome === SriImportOutcome::Created ? 1 : 0,
                    updated: $import->outcome === SriImportOutcome::Updated ? 1 : 0,
                    skipped: $import->outcome === SriImportOutcome::Skipped ? 1 : 0,
                    fromS3: in_array($source, ['s3', 'ride'], true) ? 1 : 0,
                    fromSri: $source === 'sri' ? 1 : 0,
                ));
            } catch (Throwable $exception) {
                report($exception);
                $isRetentionFailure = $row->documentType === SriDocumentType::Withholding
                    && $row->status === SriIssuedStatus::Authorized;
                $this->recordFailure(
                    $run,
                    $path,
                    $row,
                    $isRetentionFailure ? 'issued_retention_data_unavailable' : 'issued_import_failed',
                    $isRetentionFailure
                        ? 'No fue posible obtener las retenciones desde el XML del SRI ni desde el RIDE.'
                        : 'No fue posible guardar el comprobante emitido.',
                );
                $result = $result->merge(new SriChunkImportResult(found: 1, failed: 1));
            }
        }

        return $result;
    }

    private function importFromSri(
        Company $company,
        SriIssuedReportRow $row,
        SriSyncRun $run,
        bool $force = false,
    ): ?SriImportResult {
        if (! $this->shouldQuerySri($row)) {
            return null;
        }

        try {
            $authorization = $this->gateway->query(new AuthorizationQuery($row->accessKey));

            if (! $authorization->isAuthorized() || ! $authorization->hasXml()) {
                return null;
            }

            $xml = (string) $authorization->xml;
            $data = $this->parser->parse($xml);
            $issuerRuc = (string) preg_replace('/\D+/', '', $data->issuerRuc);

            if ($data->accessKey !== $row->accessKey
                || $data->documentType !== $row->documentType
                || $issuerRuc !== $company->ruc) {
                throw new \UnexpectedValueException('El XML autorizado no coincide con el reporte emitido.');
            }

            if ($row->documentType === SriDocumentType::Withholding && $data->retentions === []) {
                throw new \UnexpectedValueException('El XML autorizado no contiene líneas de retención.');
            }

            return $this->persistXml->handle(
                company: $company,
                data: $data,
                xml: $xml,
                run: $run,
                force: $force,
                ridePath: $row->ridePath,
            );
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function storedDocument(Company $company, string $accessKey): ?FiscalDocument
    {
        return FiscalDocument::query()
            ->where('company_id', $company->id)
            ->where('access_key', $accessKey)
            ->first();
    }

    /**
     * Un comprobante autorizado ya descargado del SRI no cambia. Se reutiliza
     * la copia persistida mientras conserve el XML íntegro; si falta o está
     * incompleto (p. ej. una retención sin líneas) se vuelve a consultar.
     */
    private function canReuseStoredXml(?FiscalDocument $document, SriIssuedReportRow $row): bool
    {
        if (! $document instanceof FiscalDocument) {
            return false;
        }

        if ($row->status !== SriIssuedStatus::Authorized
            || $document->status !== FiscalDocument::STATUS_AUTHORIZED
            || $document->direction !== FiscalDocument::DIRECTION_ISSUED) {
            return false;
        }

        if (! is_string($document->xml_sha256)
            || preg_match('/^[0-9a-f]{64}$/', $document->xml_sha256) !== 1
            || (int) $document->xml_size <= 0) {
            return false;
        }

        return $row->documentType !== SriDocumentType::Withholding
            || $document->retentions()->exists();
    }

    private function shouldQuerySri(SriIssuedReportRow $row): bool
    {
        if ($row->status !== SriIssuedStatus::Authorized || $this->sriWindowDays < 0) {
            return false;
        }

        $issueDate = Carbon::createFromFormat('!Y-m-d', $row->issueDate);

        if ($issueDate === null) {
            return false;
        }

        $today = now()->startOfDay();

        return $issueDate->lessThanOrEqualTo($today)
            && $issueDate->diffInDays($today) <= $this->sriWindowDays;
    }

    private function recordOutcome(
        SriSyncRun $run,
        SriRobotObjectPath $path,
        SriIssuedReportRow $row,
        SriImportOutcome $outcome,
        string $source,
    ): void {
        $key = $this->recordPath($path, $row);

        SriSyncRunFile::query()->updateOrCreate(
            ['run_id' => $run->id, 's3_key' => $key],
            [
                'file_name' => basename($key),
                'document_type' => $row->documentType,
                'checksum' => null,
                'status' => SriSyncRunFileStatus::Processed,
                'error_code' => null,
                'error_message' => null,
                'import_outcome' => $outcome,
                'source' => $source,
                'processed_at' => now(),
            ],
        );
    }

    private function recordFailure(
        SriSyncRun $run,
        SriRobotObjectPath $path,
        SriIssuedReportRow $row,
        string $errorCode,
        string $errorMessage,
    ): void {
        $key = $this->recordPath($path, $row);

        SriSyncRunFile::query()->updateOrCreate(
            ['run_id' => $run->id, 's3_key' => $key],
            [
                'file_name' => basename($key),
                'document_type' => $row->documentType,
                'status' => SriSyncRunFileStatus::Invalid,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'import_outcome' => null,
                'source' => null,
                'processed_at' => now(),
            ],
        );
    }

    private function recordPath(SriRobotObjectPath $path, SriIssuedReportRow $row): string
    {
        return $path->directory().'/emitidas-importadas/'
            .$row->documentType->slug().'/'.$row->status->slug().'/'.$row->accessKey.'.json';
    }
}
