<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Data;

use App\Domain\Fiscal\Enums\RetentionRateKind;

/**
 * Una fila de una tabla de retenciones, ya normalizada.
 *
 * Se usa tanto para la carga desde Excel o CSV como para la copia entre tablas.
 * `rate` es nulo cuando `kind` es `Conditional`: la tarifa depende del caso y
 * vive en `options`.
 */
final readonly class RetentionTableRow
{
    /**
     * @param  list<array{rate: string|null, condition_key: string|null, condition_label: string|null, legal_basis?: string|null}>  $options
     */
    public function __construct(
        public string $code,
        public string $label,
        public ?string $form103Field = null,
        public ?string $rate = null,
        public RetentionRateKind $kind = RetentionRateKind::Fixed,
        public ?string $rateExpression = null,
        public bool $changedInPublication = false,
        public ?string $legalBasis = null,
        public array $options = [],
    ) {}

    /**
     * Compara dos filas del mismo código para el diff entre publicaciones.
     */
    public function differsFrom(self $other): bool
    {
        return $this->rate !== $other->rate
            || $this->kind !== $other->kind
            || $this->rateExpression !== $other->rateExpression
            || $this->label !== $other->label
            || $this->form103Field !== $other->form103Field;
    }
}
