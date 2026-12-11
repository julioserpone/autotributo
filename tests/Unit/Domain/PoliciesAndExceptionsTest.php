<?php

declare(strict_types=1);

use App\Domain\Classification\Exceptions\InvalidClassifierOutput;
use App\Domain\Fiscal\Exceptions\FiscalDeclarationNotReady;
use App\Domain\Sri\Exceptions\SriSyncAlreadyRunning;
use App\Domain\Tenancy\Exceptions\UserAlreadyInTenant;

it('describen los fallos del clasificador con su código', function (InvalidClassifierOutput $exception, string $code): void {
    expect($exception)->toBeInstanceOf(InvalidClassifierOutput::class)
        ->and($exception->errorCode())->toBe($code);
})->with([
    [InvalidClassifierOutput::malformedJson(), 'invalid_json'],
    [InvalidClassifierOutput::unexpectedShape(), 'unexpected_shape'],
    [InvalidClassifierOutput::unknownCategory('2.9'), 'unknown_category'],
    [InvalidClassifierOutput::confidenceOutOfRange(), 'confidence_out_of_range'],
    [InvalidClassifierOutput::invalidReason(), 'invalid_reason'],
    [InvalidClassifierOutput::malformedProviderResponse(), 'malformed_provider_response'],
]);

it('no filtra la categoría desconocida en el mensaje', function (): void {
    expect(InvalidClassifierOutput::unknownCategory('2.9')->getMessage())->toContain('2.9');
});

it('describe la respuesta malformada del proveedor', function (): void {
    $exception = InvalidClassifierOutput::malformedProviderResponse();

    expect($exception->getMessage())->toContain('texto esperado')
        ->and($exception->errorCode())->toBe('malformed_provider_response');
});

it('describe un run de sincronización ya activo', function (): void {
    expect((new SriSyncAlreadyRunning)->getMessage())->toContain('sincronización activa')
        ->and((new SriSyncAlreadyRunning)->runPublicId)->toBeNull()
        ->and(SriSyncAlreadyRunning::forRun('run-123')->getMessage())->toContain('run run-123')
        ->and(SriSyncAlreadyRunning::forRun('run-123')->runPublicId)->toBe('run-123');
});

it('describe cuando un usuario ya pertenece al estudio', function (): void {
    expect((new UserAlreadyInTenant('ana@example.com'))->getMessage())
        ->toContain('ana@example.com')
        ->toContain('ya pertenece');
});

it('describe la falta de agregados en una declaración', function (): void {
    expect(FiscalDeclarationNotReady::withoutPeriod()->getMessage())->toContain('comprobantes procesados')
        ->and(FiscalDeclarationNotReady::aggregationFailed('timeout')->getMessage())->toContain('timeout')
        ->and(FiscalDeclarationNotReady::aggregationFailed(null)->getMessage())->toContain('no ha terminado');
});
