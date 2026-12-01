<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Impuesto declarado en una línea individual del comprobante.
 */
final class FiscalDocumentItemTax extends Model
{
    use BelongsToTenant;

    protected $table = 'fiscal_document_item_taxes';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'base_cents' => 'integer',
        'amount_cents' => 'integer',
    ];

    /**
     * @return BelongsTo<FiscalDocumentItem, $this>
     */
    public function fiscalDocumentItem(): BelongsTo
    {
        return $this->belongsTo(FiscalDocumentItem::class);
    }
}
