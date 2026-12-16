<?php

declare(strict_types=1);

namespace App\Domain\Sri\Data;

use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use InvalidArgumentException;

/**
 * Claves lógicas de los objetos que escribe `sri-txt-robot` en S3.
 *
 * El robot usa la jerarquía `{ambiente}/{ruc}/{periodo}` y, desde la descarga
 * de XML por fila, deja cada comprobante en
 * `{ambiente}/{ruc}/{periodo}/{tipo}-recibidas-{periodo}-xml/{clave}.xml`.
 * El prefijo opcional del bucket se configura en el disco `sri` de Laravel, no
 * en esta clase, para que las claves persistidas sean estables y legibles.
 */
final readonly class SriRobotObjectPath
{
    public string $environment;

    public string $ruc;

    public string $period;

    public function __construct(string $environment, string $ruc, string $period)
    {
        $environment = strtolower(trim($environment));
        $ruc = trim($ruc);
        $period = trim($period);

        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $environment) !== 1) {
            throw new InvalidArgumentException("Ambiente de robot inválido: {$environment}.");
        }

        if (preg_match('/^\d{10}(\d{3})?$/', $ruc) !== 1) {
            throw new InvalidArgumentException("RUC inválido: {$ruc}.");
        }

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])(-(0[1-9]|[12]\d|3[01]))?$/', $period) !== 1) {
            throw new InvalidArgumentException("Período inválido: {$period}.");
        }

        $this->environment = $environment;
        $this->ruc = $ruc;
        $this->period = $period;
    }

    public function directory(): string
    {
        return "{$this->environment}/{$this->ruc}/{$this->period}";
    }

    public function prefix(): string
    {
        return $this->directory().'/';
    }

    public function textReport(
        SriDocumentType $type,
        SriSyncFlow $flow = SriSyncFlow::Received,
        ?SriIssuedStatus $status = null,
    ): string {
        if ($flow === SriSyncFlow::Received) {
            return "{$this->directory()}/{$type->slug()}-recibidas-{$this->period}.txt";
        }

        if ($status === null) {
            throw new InvalidArgumentException('El estado es obligatorio para construir la ruta de emitidos.');
        }

        return "{$this->directory()}/{$type->slug()}-emitidas-{$this->period}-{$status->slug()}.txt";
    }

    public function accessKeys(
        SriDocumentType $type,
        SriSyncFlow $flow = SriSyncFlow::Received,
        ?SriIssuedStatus $status = null,
    ): string {
        if ($flow === SriSyncFlow::Received) {
            return "{$this->directory()}/{$type->slug()}-recibidas-{$this->period}-claves.json";
        }

        if ($status === null) {
            throw new InvalidArgumentException('El estado es obligatorio para construir la ruta de claves emitidas.');
        }

        return "{$this->directory()}/{$type->slug()}-emitidas-{$this->period}-{$status->slug()}-claves.json";
    }

    public function rideDirectory(SriDocumentType $type, SriIssuedStatus $status): string
    {
        return "{$this->directory()}/{$type->slug()}-emitidas-{$this->period}-ride/{$status->slug()}";
    }

    public function ride(SriDocumentType $type, SriIssuedStatus $status, string $accessKey): string
    {
        if (preg_match('/^\d{49}$/', $accessKey) !== 1) {
            throw new InvalidArgumentException('Clave de acceso inválida.');
        }

        return "{$this->rideDirectory($type, $status)}/{$accessKey}.pdf";
    }

    /**
     * Carpeta donde el robot deja el XML de cada comprobante, con el
     * nombre `{clave de acceso}.xml`. Con el prefijo `*` se obtiene el patrón
     * de listado `...-xml/*.xml`.
     */
    public function xmlDirectory(SriDocumentType $type): string
    {
        return "{$this->directory()}/{$type->slug()}-recibidas-{$this->period}-xml";
    }

    public function xml(SriDocumentType $type, string $accessKey): string
    {
        if (preg_match('/^\d{49}$/', $accessKey) !== 1) {
            throw new InvalidArgumentException('Clave de acceso inválida.');
        }

        return "{$this->xmlDirectory($type)}/{$accessKey}.xml";
    }

    public function manifest(): string
    {
        return "{$this->directory()}/manifest.json";
    }
}
