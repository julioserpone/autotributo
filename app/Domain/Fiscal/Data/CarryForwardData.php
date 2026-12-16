<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Data;

/**
 * Saldo arrastrado de la declaración 104 cerrada anterior (F5-09f).
 *
 * El formulario del SRI copia cinco casilleros de la declaración cerrada
 * anterior del mismo contribuyente y periodicidad: `483` (de `485`), `605`
 * (de `615`), `606` (de `617`), `607` (de `618`) y `608` (de `619`). Son de
 * solo lectura en el período actual: se copian, no se editan.
 *
 * `status` distingue una fuente real (`completed`) de la ausencia de fuente
 * (`pending`): sin declaración previa local cerrada, o si el casillero de
 * origen no tiene valor conocido, el borrador no presenta la cifra como cero.
 * El contador puede confirmarla por override, que la deja en
 * `confirmed_zero` si el valor confirmado es cero.
 */
final readonly class CarryForwardData
{
    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CONFIRMED_ZERO = 'confirmed_zero';

    public const STATUS_PENDING = 'pending';

    /**
     * @param  array{field: string, value_cents: int}|null  $source  Casillero de
     *                                                               la declaración anterior del que sale el saldo (`485`, `615`,
     *                                                               `617`, `618` o `619`).
     */
    public function __construct(
        public string $status,
        public ?int $declarationId,
        public ?string $periodLabel,
        public ?array $source,
        public int $valueCents,
    ) {}

    /**
     * ¿La cifra proviene de una fuente concreta?
     *
     * `pending` no permite presentar el casillero como cero: queda sin fuente.
     */
    public function hasSource(): bool
    {
        return $this->status === self::STATUS_COMPLETED
            || $this->status === self::STATUS_CONFIRMED_ZERO;
    }

    public function sourceField(): ?string
    {
        return $this->source['field'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'declaration_id' => $this->declarationId,
            'period_label' => $this->periodLabel,
            'source' => $this->source,
            'value_cents' => $this->hasSource() ? $this->valueCents : null,
        ];
    }
}
