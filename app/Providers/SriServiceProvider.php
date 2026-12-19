<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Classification\Actions\ClassifyFiscalDocumentItems;
use App\Domain\FiscalDocuments\Actions\ApplyIvaNatureRules;
use App\Domain\Sri\Actions\AggregateSriRunFiles;
use App\Domain\Sri\Actions\FinalizeSriRun;
use App\Domain\Sri\Actions\ImportSriIssuedRows;
use App\Domain\Sri\Actions\ImportSriKeys;
use App\Domain\Sri\Actions\ImportSriRun;
use App\Domain\Sri\Actions\ParseSriIssuedRun;
use App\Domain\Sri\Actions\ParseSriRun;
use App\Domain\Sri\Actions\PersistSriFiscalDocument;
use App\Domain\Sri\Actions\PersistSriIssuedReportRow;
use App\Domain\Sri\Actions\ReconcileSriRun;
use App\Domain\Sri\Actions\ReconcileSriRuns;
use App\Domain\Sri\Actions\RecoverSriRunFromS3;
use App\Domain\Sri\Actions\ResolveStaleSriRun;
use App\Domain\Sri\Actions\S3SriXmlRecovery;
use App\Domain\Sri\Actions\StartSriSync;
use App\Domain\Sri\Contracts\SriAuthorizationGateway;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Sri\Contracts\SriRobotGateway;
use App\Domain\Sri\Contracts\SriRobotObjectStore;
use App\Domain\Sri\Contracts\SriXmlRecovery;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Observers\SriSyncRunObserver;
use App\Domain\Sri\Parsers\PeriodBatchBuilder;
use App\Domain\Sri\Parsers\SriIssuedReportParser;
use App\Domain\Sri\Parsers\SriRideRetentionParser;
use App\Integrations\Sri\FakeSriAuthorizationGateway;
use App\Integrations\Sri\FakeSriRobotGateway;
use App\Integrations\Sri\FilesystemSriRobotObjectStore;
use App\Integrations\Sri\LambdaSriRobotGateway;
use App\Integrations\Sri\PackageSriAuthorizationGateway;
use App\Integrations\Sri\PackageSriFiscalDocumentParser;
use Aws\Lambda\LambdaClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use JulioSerpone\SriComprobantes\Client\AutorizacionClient;
use JulioSerpone\SriComprobantes\Config\SriEnvironment;
use JulioSerpone\SriComprobantes\Config\SriService;
use JulioSerpone\SriComprobantes\Retry\RetryPolicy;
use JulioSerpone\SriComprobantes\Transport\SoapTransport;

/**
 * Construye los adaptadores de SRI sin acoplar el dominio a SOAP ni a AWS.
 */
final class SriServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SriAuthorizationGateway::class, function (Application $app): SriAuthorizationGateway {
            $driver = (string) config('sri.authorization.driver', 'package');

            if ($driver === 'fake') {
                return new FakeSriAuthorizationGateway;
            }

            if ($driver !== 'package') {
                throw new InvalidArgumentException("Driver de consulta SRI no soportado: {$driver}.");
            }

            $clients = [];

            foreach ([SriEnvironment::PRUEBAS, SriEnvironment::PRODUCCION] as $environment) {
                $transport = new SoapTransport(
                    wsdl: $environment->wsdl(SriService::AUTORIZACION),
                    connectionTimeout: (float) config('sri.authorization.connection_timeout', 10),
                    timeout: (float) config('sri.authorization.timeout', 30),
                );
                $clients[$environment->value] = new AutorizacionClient($transport);
            }

            $retry = new RetryPolicy(
                maxAttempts: (int) config('sri.authorization.retry.attempts', 3),
                baseDelayMs: (int) config('sri.authorization.retry.base_delay_ms', 250),
                maxDelayMs: (int) config('sri.authorization.retry.max_delay_ms', 5000),
            );

            return new PackageSriAuthorizationGateway(
                $clients,
                $retry,
            );
        });

        $this->app->singleton(SriFiscalDocumentParser::class, function (Application $app): SriFiscalDocumentParser {
            return new PackageSriFiscalDocumentParser;
        });

        $this->app->singleton(SriRobotGateway::class, function (Application $app): SriRobotGateway {
            $driver = (string) config('sri.robot.driver', 'fake');

            if ($driver === 'fake') {
                return new FakeSriRobotGateway;
            }

            if ($driver !== 'lambda') {
                throw new InvalidArgumentException("Driver de robot SRI no soportado: {$driver}.");
            }

            return new LambdaSriRobotGateway(
                new LambdaClient([
                    'version' => 'latest',
                    'region' => (string) config('sri.robot.region', 'us-east-1'),
                ]),
                (string) config('sri.robot.function', 'sri-txt-robot'),
                (string) config('sri.robot.public_key', ''),
                (string) config('sri.robot.callback_url', ''),
            );
        });

        $this->app->singleton(SriRobotObjectStore::class, function (Application $app): SriRobotObjectStore {
            return new FilesystemSriRobotObjectStore(
                Storage::disk((string) config('sri.robot.output_disk', 'sri')),
            );
        });

        $this->app->bind(StartSriSync::class, function (Application $app): StartSriSync {
            return new StartSriSync(
                $app->make(SriRobotGateway::class),
                (int) config('sri.sync.max_days_per_run', 93),
                (int) config('sri.sync.max_calls_per_minute', 6),
            );
        });

        $this->app->singleton(ReconcileSriRun::class, function (Application $app): ReconcileSriRun {
            return new ReconcileSriRun(
                $app->make(SriRobotObjectStore::class),
                (string) config('sri.robot.environment', 'dev'),
            );
        });

        $this->app->singleton(SriXmlRecovery::class, function (Application $app): SriXmlRecovery {
            return new S3SriXmlRecovery(
                $app->make(SriRobotObjectStore::class),
                (string) config('sri.robot.environment', 'dev'),
            );
        });

        $this->app->singleton(RecoverSriRunFromS3::class, function (Application $app): RecoverSriRunFromS3 {
            return new RecoverSriRunFromS3(
                $app->make(SriRobotObjectStore::class),
                $app->make(SriXmlRecovery::class),
                $app->make(ReconcileSriRun::class),
                (string) config('sri.robot.environment', 'dev'),
            );
        });

        $this->app->singleton(ResolveStaleSriRun::class, function (Application $app): ResolveStaleSriRun {
            return new ResolveStaleSriRun(
                $app->make(RecoverSriRunFromS3::class),
                $app->make(FinalizeSriRun::class),
                (int) config('sri.sync.stale_after_minutes', 30),
            );
        });

        $this->app->singleton(ReconcileSriRuns::class, function (Application $app): ReconcileSriRuns {
            return new ReconcileSriRuns(
                $app->make(ReconcileSriRun::class),
                $app->make(RecoverSriRunFromS3::class),
                $app->make(ResolveStaleSriRun::class),
                (int) config('sri.sync.orphan_alert_threshold', 3),
            );
        });

        $this->app->singleton(PersistSriFiscalDocument::class, fn (Application $app): PersistSriFiscalDocument => new PersistSriFiscalDocument(
            $app->make(ClassifyFiscalDocumentItems::class),
            $app->make(ApplyIvaNatureRules::class),
        ));

        $this->app->singleton(ImportSriKeys::class, function (Application $app): ImportSriKeys {
            return new ImportSriKeys(
                $app->make(SriAuthorizationGateway::class),
                $app->make(SriFiscalDocumentParser::class),
                $app->make(PersistSriFiscalDocument::class),
                $app->make(SriXmlRecovery::class),
                (string) config('sri.robot.environment', 'dev'),
                (bool) config('sri.authorization.fallback_to_sri', true),
                (int) config('sri.authorization.window_days', 45),
            );
        });

        $this->app->singleton(ParseSriIssuedRun::class, function (Application $app): ParseSriIssuedRun {
            return new ParseSriIssuedRun(
                $app->make(SriRobotObjectStore::class),
                new SriIssuedReportParser,
                (string) config('sri.robot.environment', 'dev'),
            );
        });

        $this->app->singleton(ImportSriIssuedRows::class, function (Application $app): ImportSriIssuedRows {
            return new ImportSriIssuedRows(
                $app->make(SriAuthorizationGateway::class),
                $app->make(SriFiscalDocumentParser::class),
                $app->make(SriRobotObjectStore::class),
                new SriRideRetentionParser,
                $app->make(PersistSriIssuedReportRow::class),
                $app->make(PersistSriFiscalDocument::class),
                (string) config('sri.robot.environment', 'dev'),
                (int) config('sri.authorization.issued_window_days', 15),
            );
        });

        $this->app->singleton(FinalizeSriRun::class, fn (Application $app): FinalizeSriRun => new FinalizeSriRun(
            $app->make(AggregateSriRunFiles::class),
        ));

        $this->app->singleton(ImportSriRun::class, function (Application $app): ImportSriRun {
            return new ImportSriRun(
                $app->make(ParseSriRun::class),
                $app->make(ImportSriKeys::class),
                $app->make(ImportSriIssuedRows::class),
                $app->make(FinalizeSriRun::class),
            );
        });

        $this->app->singleton(ParseSriRun::class, function (Application $app): ParseSriRun {
            return new ParseSriRun(
                $app->make(SriRobotObjectStore::class),
                new PeriodBatchBuilder,
                (string) config('sri.robot.environment', 'dev'),
                $app->make(RecoverSriRunFromS3::class),
                $app->make(ParseSriIssuedRun::class),
            );
        });
    }

    public function boot(): void
    {
        SriSyncRun::observe(SriSyncRunObserver::class);
    }
}
