<?php

declare(strict_types=1);

use App\Domain\Sri\Data\SriManifestScan;
use App\Domain\Sri\Data\SriSyncBatch;
use App\Domain\Sri\Data\SriTextReportParseResult;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Parsers\AccessKeyListParser;
use App\Support\Http\ProblemDetails;
use Tests\Support\Sri\AccessKeyFactory;

it('construye respuestas Problem Details con el contrato RFC 9457', function (): void {
    $response = ProblemDetails::make(400, 'bad-request', 'Solicitud inválida', 'Falta un campo');

    expect($response->getStatusCode())->toBe(400)
        ->and($response->headers->get('Content-Type'))->toBe(ProblemDetails::CONTENT_TYPE)
        ->and($response->getData(true))->toMatchArray([
            'type' => ProblemDetails::BASE_URI.'bad-request',
            'title' => 'Solicitud inválida',
            'status' => 400,
            'detail' => 'Falta un campo',
        ]);
});

it('omite el detalle y los errores cuando vienen vacíos', function (): void {
    $data = ProblemDetails::make(404, 'not-found', 'Recurso no encontrado', '')->getData(true);

    expect($data)->not->toHaveKey('detail')
        ->and($data)->not->toHaveKey('errors');
});

it('incluye los errores por campo en una validación', function (): void {
    $data = ProblemDetails::validation(['year' => ['El año es obligatorio.']])->getData(true);

    expect($data['status'])->toBe(422)
        ->and($data['type'])->toBe(ProblemDetails::BASE_URI.'validation-failed')
        ->and($data['errors'])->toBe(['year' => ['El año es obligatorio.']]);
});

it('expone los atajos de error con su código HTTP', function (): void {
    expect(ProblemDetails::unauthorized()->getStatusCode())->toBe(401)
        ->and(ProblemDetails::forbidden()->getStatusCode())->toBe(403)
        ->and(ProblemDetails::notFound()->getStatusCode())->toBe(404)
        ->and(ProblemDetails::serverError()->getStatusCode())->toBe(500);
});

it('devuelve 409 con datos extra y 429 con Retry-After', function (): void {
    $conflict = ProblemDetails::conflict('already-running', 'Ya hay un run', ['run_id' => 'run-1']);
    $limited = ProblemDetails::tooManyRequests(30);

    expect($conflict->getStatusCode())->toBe(409)
        ->and($conflict->getData(true)['run_id'])->toBe('run-1')
        ->and($limited->getStatusCode())->toBe(429)
        ->and($limited->headers->get('Retry-After'))->toBe('30')
        ->and($limited->getData(true)['retry_after'])->toBe(30);
});

it('rechaza un período inválido al parsear el TXT', function (): void {
    expect(fn (): SriTextReportParseResult => (new AccessKeyListParser)->parse('123', '2026/09'))
        ->toThrow(InvalidArgumentException::class);
});

it('parsea un TXT histórico tolerando BOM, CRLF, vacíos y duplicados', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000001');
    $contents = "\xEF\xBB\xBF{$key}\r\n\r\n{$key}\nno-es-clave\n";

    $result = (new AccessKeyListParser)->parse($contents, '2026-09');

    expect($result->accessKeys)->toHaveCount(1)
        ->and($result->duplicateLines)->toBe(1)
        ->and($result->invalidLines)->toHaveCount(1)
        ->and($result->emptyLines)->toBe(2);
});

it('parsea un TXT tabular usando la columna CLAVE_ACCESO', function (): void {
    $key = AccessKeyFactory::make(sequential: '000000002');
    $contents = "FECHA\tCLAVE_ACCESO\tESTADO\n2026-09-10\t{$key}\tOK\n2026-09-11\t\tOK\n";

    $result = (new AccessKeyListParser)->parse($contents, '2026-09');

    expect($result->accessKeys)->toHaveCount(1)
        ->and($result->accessKeys[0]->value)->toBe($key)
        ->and($result->emptyLines)->toBe(2)
        ->and($result->totalLines)->toBe(3);
});

it('exige al menos un run en un lote de sincronización', function (): void {
    expect(fn (): SriSyncBatch => new SriSyncBatch([]))
        ->toThrow(InvalidArgumentException::class);
});

it('expone el primero y el total de un lote', function (): void {
    $run = new SriSyncRun;

    $batch = new SriSyncBatch([$run, new SriSyncRun]);

    expect($batch->first())->toBe($run)
        ->and($batch->count())->toBe(2);
});

it('interpreta el manifiesto v1 sin identidad de ejecución', function (): void {
    $scan = SriManifestScan::from(['generadoEn' => '2026-09-20T10:00:00Z', 'descargas' => []]);

    expect($scan->runId)->toBeNull()
        ->and($scan->origen)->toBeNull()
        ->and($scan->isComplete())->toBeTrue()
        ->and($scan->belongsTo(new SriSyncRun))->toBeNull()
        ->and($scan->descargas())->toBe([])
        ->and($scan->generatedAt)->not->toBeNull();
});

it('atribuye el manifiesto al run por run_id o event_id', function (): void {
    $run = new SriSyncRun(['public_id' => 'run-public', 'callback_event_id' => 'evt-1']);

    $byRun = SriManifestScan::from(['ejecucion' => ['run_id' => 'run-public', 'estado' => 'ok']]);
    $byEvent = SriManifestScan::from(['ejecucion' => ['event_id' => 'evt-1']]);
    $manual = SriManifestScan::from(['ejecucion' => ['origen' => 'manual']]);
    $other = SriManifestScan::from(['ejecucion' => ['run_id' => 'otro']]);

    expect($byRun->belongsTo($run))->toBeTrue()
        ->and($byEvent->belongsTo($run))->toBeTrue()
        ->and($manual->belongsTo($run))->toBeFalse()
        ->and($other->belongsTo($run))->toBeFalse();
});

it('detecta una ejecución incompleta y una publicación antigua', function (): void {
    $run = new SriSyncRun;
    $run->started_at = now();
    $run->created_at = now();

    $partial = SriManifestScan::from(['ejecucion' => ['estado' => 'partial']]);
    $old = SriManifestScan::from(['generadoEn' => now()->subDays(5)->toIso8601String()]);
    $noDate = SriManifestScan::from(['ejecucion' => []]);

    expect($partial->isComplete())->toBeFalse()
        ->and($old->isRecent($run))->toBeFalse()
        ->and($noDate->isRecent($run))->toBeFalse();
});

it('ignora una fecha de generación inválida', function (): void {
    $scan = SriManifestScan::from(['generadoEn' => 'no-es-fecha']);

    expect($scan->generatedAt)->toBeNull();
});
