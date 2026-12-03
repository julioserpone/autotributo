<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Retención practicada en un comprobante de retención (tipo 07).
 *
 * @property int $id
 * @property int $fiscal_document_id
 * @property string $tax_type
 * @property string|null $retention_code
 * @property int|null $retention_rate_id
 * @property int $base_cents
 * @property string $rate
 * @property int $amount_cents
 * @property string|null $support_document_type
 * @property string|null $document_number
 * @property Carbon|null $support_document_date
 */
final class RetentionLine extends Model
{
    use BelongsToTenant;

    protected $table = 'retention_lines';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'base_cents' => 'integer',
        'amount_cents' => 'integer',
        'support_document_date' => 'date',
    ];

    /**
     * @return BelongsTo<FiscalDocument, $this>
     */
    public function fiscal_document(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class);
    }

    /**
     * @return BelongsTo<RetentionRate, $this>
     */
    public function retentionRate(): BelongsTo
    {
        return $this->belongsTo(RetentionRate::class);
    }
}
