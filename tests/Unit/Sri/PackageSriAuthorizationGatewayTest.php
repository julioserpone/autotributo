<?php

declare(strict_types=1);

use App\Domain\Sri\Data\AuthorizationQuery;
use App\Domain\Sri\Enums\AuthorizationStatus;
use App\Domain\Sri\Exceptions\SriGatewayException;
use App\Integrations\Sri\PackageSriAuthorizationGateway;
use JulioSerpone\SriComprobantes\Client\AutorizacionClient;
use JulioSerpone\SriComprobantes\Exception\TransportException;
use JulioSerpone\SriComprobantes\Retry\RetryPolicy;
use Tests\Support\Sri\FakeTransport;

function packageGatewayAccessKey(string $digit): string
{
    return str_repeat($digit, 23).'1'.str_repeat($digit, 25);
}

function gatewayWith(FakeTransport $transport): PackageSriAuthorizationGateway
{
    return new PackageSriAuthorizationGateway(
        ['1' => new AutorizacionClient($transport), '2' => new AutorizacionClient($transport)],
        new RetryPolicy(maxAttempts: 1),
    );
}

it('normaliza una autorización y conserva el XML', function (): void {
    $key = str_repeat('1', 49);
    $transport = new FakeTransport([
        'RespuestaAutorizacionComprobante' => [
            'claveAccesoConsultada' => $key,
            'numeroComprobantes' => '1',
            'autorizaciones' => [
                'autorizacion' => [
                    'estado' => 'AUTORIZADO',
                    'numeroAutorizacion' => 'AUT-001',
                    'fechaAutorizacion' => '2026-10-20T10:00:00.000-05:00',
                    'ambiente' => 'PRUEBAS',
                    'comprobante' => '<factura/>',
                    'mensajes' => [
                        'mensaje' => [
                            'identificador' => '43',
                            'mensaje' => 'Comprobante autorizado.',
                            'tipo' => 'ADVERTENCIA',
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $result = gatewayWith($transport)->query(new AuthorizationQuery($key));

    expect($result->status)->toBe(AuthorizationStatus::Authorized)
        ->and($result->authorizationNumber)->toBe('AUT-001')
        ->and($result->authorizedAt?->format(DATE_ATOM))->toBe('2026-10-20T10:00:00-05:00')
        ->and($result->environment)->toBe('PRUEBAS')
        ->and($result->xml)->toBe('<factura/>')
        ->and($result->sriStatus)->toBe('AUTORIZADO')
        ->and($result->messages)->toHaveCount(1)
        ->and($result->messages[0]->isWarning())->toBeTrue();

    expect($transport->calls)->toBe([
        ['operation' => 'autorizacionComprobante', 'arguments' => ['claveAccesoComprobante' => $key]],
    ]);
});

it('traduce un comprobante rechazado sin confundirlo con error de transporte', function (): void {
    $key = str_repeat('2', 49);
    $transport = new FakeTransport([
        'RespuestaAutorizacionComprobante' => [
            'claveAccesoConsultada' => $key,
            'numeroComprobantes' => '1',
            'autorizaciones' => [
                'autorizacion' => [
                    'estado' => 'RECHAZADO',
                    'mensajes' => null,
                ],
            ],
        ],
    ]);

    $result = gatewayWith($transport)->query(new AuthorizationQuery($key));

    expect($result->status)->toBe(AuthorizationStatus::Rejected)
        ->and($result->isRejected())->toBeTrue()
        ->and($result->xml)->toBeNull();
});

it('marca PPR como procesamiento y reintentable', function (): void {
    $key = packageGatewayAccessKey('3');
    $transport = new FakeTransport([
        'RespuestaAutorizacionComprobante' => [
            'claveAccesoConsultada' => $key,
            'numeroComprobantes' => '1',
            'autorizaciones' => [
                'autorizacion' => ['estado' => 'PPR'],
            ],
        ],
    ]);

    $result = gatewayWith($transport)->query(new AuthorizationQuery($key));

    expect($result->status)->toBe(AuthorizationStatus::Processing)
        ->and($result->status->isRetryable())->toBeTrue();
});

it('devuelve no encontrado cuando el SRI no entrega autorizaciones', function (): void {
    $key = packageGatewayAccessKey('4');
    $transport = new FakeTransport([
        'RespuestaAutorizacionComprobante' => [
            'claveAccesoConsultada' => $key,
            'numeroComprobantes' => '0',
            'autorizaciones' => null,
        ],
    ]);

    $result = gatewayWith($transport)->query(new AuthorizationQuery($key));

    expect($result->status)->toBe(AuthorizationStatus::NotFound)
        ->and($result->sriStatus)->toBe('SIN_RESPUESTA')
        ->and($result->hasXml())->toBeFalse();
});

it('envuelve un fallo de transporte en una excepción de dominio', function (): void {
    $transport = new FakeTransport(exception: new TransportException('SOAP caído'));

    expect(fn () => gatewayWith($transport)->query(new AuthorizationQuery(packageGatewayAccessKey('5'))))
        ->toThrow(SriGatewayException::class, 'No fue posible consultar');
});

it('desenvuelve el sobre SOAP real del SRI y devuelve el comprobante autorizado', function (): void {
    $raw = (string) require __DIR__.'/../../Fixtures/sri-authorization-envelope.php';
    $transport = (new FakeTransport(exception: new TransportException('SOAP caído')))->withRawResponse($raw);

    $result = gatewayWith($transport)->query(
        new AuthorizationQuery('1709202601179001234500120010090019603451234567812'),
    );

    expect($result->status)->toBe(AuthorizationStatus::Authorized)
        ->and($result->hasXml())->toBeTrue()
        ->and($result->authorizationNumber)->toBe('1709202601179001234500120010090019603451234567812')
        ->and($result->sriStatus)->toBe('AUTORIZADO')
        ->and($result->xml)->toStartWith('<?xml version="1.0" encoding="UTF-8"?>')
        ->and($result->xml)->toContain('<ruc>1790012345001</ruc>');
});

it('falla de forma segura con una respuesta que no es XML', function (): void {
    $transport = (new FakeTransport(exception: new TransportException('SOAP caído')))
        ->withRawResponse('<html>502 Bad Gateway</html>');

    expect(fn () => gatewayWith($transport)->query(new AuthorizationQuery(packageGatewayAccessKey('6'))))
        ->toThrow(SriGatewayException::class);
});

it('consulta el endpoint correspondiente al ambiente de la clave de acceso', function (): void {
    $key = str_repeat('1', 23).'2'.str_repeat('3', 25);
    $response = [
        'RespuestaAutorizacionComprobante' => [
            'claveAccesoConsultada' => $key,
            'numeroComprobantes' => '0',
            'autorizaciones' => null,
        ],
    ];
    $testTransport = new FakeTransport($response);
    $productionTransport = new FakeTransport($response);
    $gateway = new PackageSriAuthorizationGateway(
        [
            '1' => new AutorizacionClient($testTransport),
            '2' => new AutorizacionClient($productionTransport),
        ],
        new RetryPolicy(maxAttempts: 1),
    );

    $result = $gateway->query(new AuthorizationQuery($key));

    expect($result->status)->toBe(AuthorizationStatus::NotFound)
        ->and($testTransport->calls)->toBe([])
        ->and($productionTransport->calls)->toHaveCount(1)
        ->and($productionTransport->calls[0]['arguments']['claveAccesoComprobante'])->toBe($key);
});
