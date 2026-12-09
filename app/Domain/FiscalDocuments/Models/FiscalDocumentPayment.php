<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Forma de pago declarada en el bloque `<pagos>` de un comprobante.
 *
 * `term_days` es el plazo convertido a días (los meses se expresan como 30).
 * El 104 usa la presencia de plazo para separar ventas de contado (480) de las
 * que van a crédito (481); el detalle se conserva para no perder una factura
 * pagada en varias partes.
 */
final class FiscalDocumentPayment extends Model
{
    use BelongsToTenant;

    protected $table = 'fiscal_document_payments';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'total_cents' => 'integer',
        'term_days' => 'integer',
        'due_date' => 'date',
    ];

    /**
     * @return BelongsTo<FiscalDocument, $this>
     */
    public function fiscalDocument(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class);
    }
}
