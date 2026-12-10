<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Database\Factories\FiscalDocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Comprobante del SRI, recibido o emitido, normalizado al modelo tributario.
 *
 * La clave de idempotencia es `(tenant_id, company_id, access_key)`: el mismo
 * comprobante puede aparecer en varios runs y debe quedar una sola fila.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property int $company_id
 * @property string $issuer_ruc
 * @property string|null $receiver_ruc
 * @property SriDocumentType $document_type
 * @property string $access_key
 * @property string $direction
 * @property Carbon $issue_date
 * @property int $subtotal_cents
 * @property int $tax_cents
 * @property int $total_cents
 * @property string|null $xml_sha256
 * @property string|null $ride_path
 * @property bool $totals_mismatch
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $updated_or_created_at
 */
final class FiscalDocument extends Model
{
    /** @use HasFactory<FiscalDocumentFactory> */
    use BelongsToTenant, HasFactory;

    public const SOURCE_SRI_ROBOT = 'sri_robot';

    public const SOURCE_SRI_REPORT = 'sri_report';

    public const SOURCE_SRI_RIDE = 'sri_ride';

    public const SOURCE_MANUAL_UPLOAD = 'manual_upload';

    public const STATUS_AUTHORIZED = 'authorized';

    public const DIRECTION_RECEIVED = 'received';

    public const DIRECTION_ISSUED = 'issued';

    protected $table = 'fiscal_documents';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'document_type' => SriDocumentType::class,
        'issue_date' => 'date',
        'authorization_date' => 'datetime',
        'first_seen_at' => 'datetime',
        'updated_or_created_at' => 'datetime',
        'totals_mismatch' => 'boolean',
        'raw' => 'array',
        'subtotal_cents' => 'integer',
        'discount_cents' => 'integer',
        'tax_cents' => 'integer',
        'ice_cents' => 'integer',
        'irbpnr_cents' => 'integer',
        'tip_cents' => 'integer',
        'total_cents' => 'integer',
    ];

    protected static function booted(): void
    {
        self::creating(function (self $fiscal_document): void {
            if (blank($fiscal_document->public_id)) {
                $fiscal_document->public_id = (string) Str::ulid();
            }
        });
    }

    protected static function newFactory(): FiscalDocumentFactory
    {
        return FiscalDocumentFactory::new();
    }

    /**
     * @return HasMany<FiscalDocumentItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(FiscalDocumentItem::class);
    }

    /**
     * @return HasMany<FiscalDocumentTax, $this>
     */
    public function taxes(): HasMany
    {
        return $this->hasMany(FiscalDocumentTax::class);
    }

    /**
     * @return HasMany<RetentionLine, $this>
     */
    public function retentions(): HasMany
    {
        return $this->hasMany(RetentionLine::class);
    }

    /**
     * @return HasMany<FiscalDocumentPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(FiscalDocumentPayment::class);
    }

    /**
     * Documentos modificados por esta nota de crédito o débito (F5-09d).
     *
     * @return HasMany<FiscalDocumentRelation, $this>
     */
    public function relatedDocuments(): HasMany
    {
        return $this->hasMany(FiscalDocumentRelation::class, 'source_fiscal_document_id');
    }

    /**
     * @return BelongsTo<SriSyncRun, $this>
     */
    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SriSyncRun::class, 'sync_run_id');
    }
}
