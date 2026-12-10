<?php

declare(strict_types=1);

namespace App\Domain\Sri\Data;

/**
 * Forma de pago declarada en el bloque `<pagos>` de una factura.
 *
 * `termDays` es el plazo convertido a días: los meses se expresan como 30 días
 * para poder clasificar la operación como contado o crédito sin depender del
 * calendario. La fecha de vencimiento es informativa; el 104 solo necesita el
 * plazo.
 */
final readonly class SriFiscalDocumentPaymentData
{
    public function __construct(
        public string $paymentMethod,
        public int $totalCents,
        public int $termDays = 0,
        public ?string $dueDate = null,
    ) {}

    /** Una operación es a crédito cuando declara un plazo mayor a cero. */
    public function isCredit(): bool
    {
        return $this->termDays > 0;
    }
}
