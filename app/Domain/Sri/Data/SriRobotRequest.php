<?php

declare(strict_types=1);

namespace App\Domain\Sri\Data;

use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use InvalidArgumentException;

/**
 * Evento que consume la función Lambda `sri-txt-robot`.
 *
 * El contrato real del robot es deliberadamente pequeño: RUC, períodos,
 * tipos de comprobante, la bandera para forzar una descarga y, cuando el
 * robot opera en modo dinámico, un sobre con las credenciales del portal.
 * El sobre se cifra con la clave pública del robot; la contraseña nunca viaja
 * en claro. El bucket y el callback viven en la configuración de la función
 * Lambda.
 */
final readonly class SriRobotRequest
{
    /** @var list<string> */
    public array $periods;

    /** @var list<string> */
    public array $documentTypes;

    /** @var list<string> */
    public array $issuedStatuses;

    /**
     * @param  list<string>  $periods  Formatos YYYY-MM o YYYY-MM-DD.
     * @param  list<string>  $documentTypes  Códigos de la ficha técnica del SRI.
     * @param  list<string>  $issuedStatuses  Estados del portal para emitidos.
     */
    public function __construct(
        public string $ruc,
        array $periods,
        array $documentTypes = [],
        public bool $force = false,
        public ?SriRobotCredentials $credentials = null,
        public SriSyncFlow $flow = SriSyncFlow::Received,
        array $issuedStatuses = ['AUT', 'NAT', 'PPR'],
        public ?string $runId = null,
    ) {
        if (preg_match('/^\d{10}(\d{3})?$/', $this->ruc) !== 1) {
            throw new InvalidArgumentException('El RUC debe tener 10 o 13 dígitos.');
        }

        if ($this->credentials !== null && $this->credentials->ruc !== $this->ruc) {
            throw new InvalidArgumentException('El RUC de las credenciales no coincide con la solicitud.');
        }

        $periods = array_values(array_unique($periods));

        if ($periods === []) {
            throw new InvalidArgumentException('La solicitud debe incluir al menos un período.');
        }

        foreach ($periods as $period) {
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])(-(0[1-9]|[12]\d|3[01]))?$/', $period) !== 1) {
                throw new InvalidArgumentException("Período inválido: {$period}.");
            }
        }

        $documentTypes = array_values(array_unique($documentTypes));

        foreach ($documentTypes as $documentType) {
            if (SriDocumentType::tryFrom($documentType) === null) {
                throw new InvalidArgumentException("Tipo de comprobante no soportado: {$documentType}.");
            }

            if ($this->flow === SriSyncFlow::Received
                && ! in_array($documentType, SriDocumentType::syncableCodes(), true)) {
                throw new InvalidArgumentException("Tipo de comprobante no disponible para recibidos: {$documentType}.");
            }
        }

        $issuedStatuses = array_values(array_unique($issuedStatuses));

        foreach ($issuedStatuses as $issuedStatus) {
            if (SriIssuedStatus::tryFrom($issuedStatus) === null) {
                throw new InvalidArgumentException("Estado de emitidos no soportado: {$issuedStatus}.");
            }
        }

        if ($issuedStatuses === []) {
            throw new InvalidArgumentException('La solicitud de emitidos debe incluir al menos un estado.');
        }

        $this->periods = $periods;
        $this->documentTypes = $documentTypes;
        $this->issuedStatuses = $issuedStatuses;
    }

    /**
     * Payload exacto que espera `sri_txt_robot.handler`.
     *
     * Las claves están en español porque forman parte del contrato externo
     * ya implementado por el robot. Si la solicitud lleva credenciales, el
     * llamador debe entregar el sobre ya sellado; así no se puede construir
     * por accidente un payload sin credenciales en modo dinámico.
     *
     * @return array<string, mixed>
     */
    public function toPayload(?string $sealedCredentials = null): array
    {
        if ($this->credentials !== null && $sealedCredentials === null) {
            throw new InvalidArgumentException('Las credenciales deben sellarse antes de construir el payload.');
        }

        if ($sealedCredentials !== null && trim($sealedCredentials) === '') {
            throw new InvalidArgumentException('El sobre de credenciales no puede estar vacío.');
        }

        $payload = [
            'ruc' => $this->ruc,
            'periodos' => $this->periods,
        ];

        // `run_id` ya forma parte del evento del robot: escribe
        // `ejecucion.run_id` en el manifiesto y la app lo usa para confirmar
        // que el manifiesto publica la ejecución de este run. Sin él, la
        // frescura se mide solo por `generadoEn` con una tolerancia de reloj.
        if ($this->runId !== null && $this->runId !== '') {
            $payload['run_id'] = $this->runId;
        }

        if ($this->flow === SriSyncFlow::Received) {
            $payload['tipos'] = $this->documentTypes;
        } else {
            $payload['flujo'] = $this->flow->robotValue();
            $payload['tipos_emitidos'] = $this->documentTypes;
            $payload['estados_emitidos'] = $this->issuedStatuses;
        }

        $payload['forzar'] = $this->force;

        if ($sealedCredentials !== null) {
            $payload['sealed_credentials'] = $sealedCredentials;
        }

        return $payload;
    }
}
