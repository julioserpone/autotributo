<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Sri\Actions\CreateSriIssuedImportRecovery;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Jobs\ProcessSriRunJob;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

final class RetrySriIssuedImportCommand extends Command
{
    protected $signature = 'sri:retry-issued-import
                            {run : ID o public_id del run emitido}
                            {--refresh : Reimporta los documentos de un run completado desde S3}';

    protected $description = 'Reimporta desde S3 un run emitido fallido o refresca uno completado';

    public function handle(TenantContext $context, CreateSriIssuedImportRecovery $recovery): int
    {
        try {
            if (! $context->isInitialized()) {
                $context->initializeDefault();
            }

            $source = $this->resolveRun((string) $this->argument('run'));

            if (! $source instanceof SriSyncRun || $source->tenant_id !== $context->id()) {
                $this->error('El run indicado no existe.');

                return self::FAILURE;
            }

            $retry = $recovery->handle($source, (bool) $this->option('refresh'));

            if ($retry->status === SriSyncRunStatus::Parsing) {
                ProcessSriRunJob::dispatch($retry->id);
                $this->info(sprintf('Recuperación %s encolada desde los archivos existentes en S3.', $retry->public_id));

                return self::SUCCESS;
            }

            if ($retry->status === SriSyncRunStatus::Failed) {
                $this->error(sprintf('La recuperación previa %s también falló.', $retry->public_id));

                return self::FAILURE;
            }

            $this->info(sprintf('La recuperación %s ya terminó con estado %s.', $retry->public_id, $retry->status->value));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('No fue posible preparar la reimportación desde S3: '.$exception->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveRun(string $identifier): ?SriSyncRun
    {
        $runs = SriSyncRun::query()->withoutGlobalScopes();

        return ctype_digit($identifier)
            ? $runs->find((int) $identifier)
            : $runs->where('public_id', $identifier)->first();
    }
}
