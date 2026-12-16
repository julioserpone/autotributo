<?php

declare(strict_types=1);

namespace App\Domain\Sri\Jobs;

use App\Domain\Sri\Actions\ImportSriIssuedRows;
use App\Domain\Sri\Actions\RefreshSriRunProgress;
use App\Domain\Sri\Data\SriIssuedReportRow;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Jobs\Concerns\TenantAware;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ImportSriIssuedChunkJob implements ShouldQueue
{
    use Batchable, Queueable, TenantAware;

    public int $tries;

    public int $timeout;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    /**
     * @param  list<SriIssuedReportRow>  $rows
     */
    public function __construct(
        public readonly int $runId,
        public readonly string $period,
        public readonly array $rows,
    ) {
        $this->tries = max(1, (int) config('sri.sync.import_tries', 3));
        $this->timeout = max(30, (int) config('sri.sync.import_timeout', 90));
        $this->queue = (string) config('sri.sync.import_queue', 'sri');
    }

    protected function handleInTenant(TenantContext $context): void
    {
        $run = SriSyncRun::query()->find($this->runId);

        if (! $run instanceof SriSyncRun) {
            Log::warning('lote emitido sin run en el tenant activo', [
                'run_id' => $this->runId,
                'tenant_id' => $context->id(),
            ]);

            return;
        }

        if ($run->status !== SriSyncRunStatus::Parsing) {
            Log::info('lote emitido omitido: el run ya no está en parsing', [
                'run_id' => $run->id,
                'status' => $run->status->value,
            ]);

            return;
        }

        $result = app(ImportSriIssuedRows::class)->handle($run, $this->period, $this->rows);
        $run = app(RefreshSriRunProgress::class)->handle($run);

        Log::info('lote emitido procesado', [
            'run_id' => $run->id,
            'period' => $this->period,
            'found' => $result->found,
            'imported' => $result->imported,
            'updated' => $result->updated,
            'skipped' => $result->skipped,
            'failed' => $result->failed,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('un lote emitido agotó los reintentos', [
            'run_id' => $this->runId,
            'period' => $this->period,
            'exception' => $exception?->getMessage(),
        ]);
    }
}
