<?php

declare(strict_types=1);

namespace App\Domain\Sri\Data;

use App\Domain\Sri\Models\SriSyncRun;
use Illuminate\Support\Carbon;

/**
 * Lectura del `manifest.json` de un período desde la perspectiva de un run.
 *
 * El robot escribe el manifiesto una sola vez, al terminar la ejecución, y lo
 * fusiona con el anterior: `descargas` conserva las entradas de corridas
 * previas del mismo período y solo se reemplazan las del tipo que volvió a
 * descargarse. Por eso `generadoEn` reciente no prueba que la lista de
 * recibidos sea de este run: una corrida de emitidos que termina ahora deja
 * `descargas` intacta y `ejecucion` con los datos de la corrida de emitidos.
 *
 * Las señales que sí atribuyen la publicación a un run son `ejecucion.run_id`
 * y `ejecucion.event_id`. `origen=manual` identifica una corrida lanzada fuera
 * de la app. Sin esos datos (manifiestos anteriores al contrato v2) la única
 * referencia es `generadoEn` con la tolerancia de reloj entre la app y la
 * Lambda.
 */
final readonly class SriManifestScan
{
    /**
     * @param  array<string, mixed>  $data  manifiesto decodificado
     */
    public function __construct(
        public array $data,
        public ?string $origen,
        public ?string $estado,
        public ?string $eventId,
        public ?string $runId,
        public ?Carbon $generatedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function from(array $data): self
    {
        $ejecucion = is_array($data['ejecucion'] ?? null) ? $data['ejecucion'] : [];

        return new self(
            data: $data,
            origen: self::string($ejecucion['origen'] ?? null),
            estado: self::string($ejecucion['estado'] ?? null),
            eventId: self::string($ejecucion['event_id'] ?? null),
            runId: self::string($ejecucion['run_id'] ?? null),
            // La raíz siempre se reescribe; `ejecucion.generadoEn` es un
            // respaldo para manifiestos sin `generadoEn` en la raíz.
            generatedAt: self::date($data['generadoEn'] ?? $ejecucion['generadoEn'] ?? null),
        );
    }

    /**
     * El manifiesto declara la ejecución de este run.
     *
     * - `true`: `run_id` o `event_id` coinciden con el run.
     * - `false`: la ejecución es de otro run o de una corrida manual.
     * - `null`: el manifiesto no trae identidad de ejecución (contrato v1).
     */
    public function belongsTo(SriSyncRun $run): ?bool
    {
        $hasIdentity = $this->runId !== null
            || $this->eventId !== null
            || $this->origen !== null;

        if (! $hasIdentity) {
            return null;
        }

        if ($this->origen === 'manual') {
            return false;
        }

        if ($this->runId !== null && $this->runId === (string) $run->public_id) {
            return true;
        }

        $eventId = $run->callback_event_id;

        if ($this->eventId !== null && is_string($eventId) && $eventId !== '') {
            return $this->eventId === $eventId;
        }

        return false;
    }

    /**
     * La corrida que escribió el manifiesto terminó completa.
     *
     * `partial` y `failed` describen una ejecución que cerró con fallos: el
     * período puede tener comprobantes incompletos y no debe darse por
     * publicado. Sin `ejecucion` (contrato v1) se acepta.
     */
    public function isComplete(): bool
    {
        return $this->estado === null || $this->estado === 'ok';
    }

    /**
     * La publicación del período es posterior (con tolerancia) a la invocación
     * del run. Tolerancia de 5 minutos por el desfase de reloj app/Lambda.
     */
    public function isRecent(SriSyncRun $run, int $toleranceMinutes = 5): bool
    {
        $generation = $this->generatedAt;

        if ($generation === null) {
            return false;
        }

        return $generation->gte(self::runStart($run)->subMinutes($toleranceMinutes));
    }

    /**
     * Entradas de recibidos publicadas por el robot.
     *
     * @return list<array<string, mixed>>
     */
    public function descargas(): array
    {
        return $this->entries($this->data['descargas'] ?? null);
    }

    /**
     * Entradas de emitidos publicadas por el robot (`emitidas.descargas`).
     *
     * El manifiesto mezcla los dos flujos: `descargas` corresponde a recibidos
     * y `emitidas.descargas` a emitidos. Un run de emitidos solo puede
     * reconciliar el segundo bloque.
     *
     * @return list<array<string, mixed>>
     */
    public function emitidas(): array
    {
        $issued = $this->data['emitidas'] ?? null;

        return $this->entries(is_array($issued) ? ($issued['descargas'] ?? null) : null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(mixed $entries): array
    {
        return is_array($entries)
            ? array_values(array_filter($entries, 'is_array'))
            : [];
    }

    private static function runStart(SriSyncRun $run): Carbon
    {
        return Carbon::instance($run->started_at ?? $run->created_at ?? now());
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
