<?php

declare(strict_types=1);

use App\Domain\Sri\Data\SriRunImportReport;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;

it('distingue los resultados de importación que persistieron datos', function (): void {
    expect(SriImportOutcome::Created->wasStored())->toBeTrue()
        ->and(SriImportOutcome::Updated->wasStored())->toBeTrue()
        ->and(SriImportOutcome::Skipped->wasStored())->toBeFalse();
});

it('clasifica los estados de archivo del run por éxito o fallo', function (): void {
    expect(SriSyncRunFileStatus::Available->isSuccessful())->toBeTrue()
        ->and(SriSyncRunFileStatus::Processed->isSuccessful())->toBeTrue()
        ->and(SriSyncRunFileStatus::Missing->isFailure())->toBeTrue()
        ->and(SriSyncRunFileStatus::Invalid->isFailure())->toBeTrue()
        ->and(SriSyncRunFileStatus::Pending->isSuccessful())->toBeFalse()
        ->and(SriSyncRunFileStatus::Pending->isFailure())->toBeFalse();
});

it('resume el reporte de importación de un run', function (): void {
    $report = new SriRunImportReport(found: 10, imported: 6, updated: 2, skipped: 1, failed: 1, status: SriSyncRunStatus::Partial);

    expect($report->stored())->toBe(8)
        ->and($report->toTotals())->toBe([
            'found' => 10,
            'imported' => 6,
            'updated' => 2,
            'skipped' => 1,
            'failed' => 1,
        ]);
});
