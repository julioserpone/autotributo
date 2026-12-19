<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Línea de detalle de un comprobante.
 *
 * `normalized_description` es la clave de las reglas de clasificación y de la
 * caché de IA; `classification_status` empieza en `pending` hasta F3.
 */
final class FiscalDocumentItem extends Model
{
    use BelongsToTenant;

    public const STATUS_PENDING = 'pending';

    public const STATUS_AUTO = 'auto';

    public const STATUS_REVIEW = 'review';

    public const STATUS_MANUAL = 'manual';

    public const IVA_NATURE_PENDING = 'pending';

    public const IVA_NATURE_CONFIRMED = 'confirmed';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_RULE = 'rule';

    protected $table = 'fiscal_document_items';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'line_number' => 'integer',
        'subtotal_cents' => 'integer',
        'total_cents' => 'integer',
        'iva_nature_reviewed_by' => 'integer',
        'iva_nature_rule_id' => 'integer',
        'iva_nature_reviewed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<FiscalDocument, $this>
     */
    public function fiscal_document(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class);
    }

    /**
     * @return HasMany<FiscalDocumentItemTax, $this>
     */
    public function taxes(): HasMany
    {
        return $this->hasMany(FiscalDocumentItemTax::class);
    }

    /**
     * @return BelongsTo<ExpenseCategory, $this>
     */
    public function expenseCategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class);
    }

    /**
     * @return HasOne<Classification, $this>
     */
    public function classification(): HasOne
    {
        return $this->hasOne(Classification::class, 'fiscal_document_item_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function ivaNatureReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'iva_nature_reviewed_by');
    }

    /**
     * Regla del estudio que confirmó la naturaleza de la línea, si aplica.
     *
     * @return BelongsTo<IvaNatureRule, $this>
     */
    public function ivaNatureRule(): BelongsTo
    {
        return $this->belongsTo(IvaNatureRule::class, 'iva_nature_rule_id');
    }

    public function hasConfirmedIvaNature(): bool
    {
        return $this->iva_nature_status === self::IVA_NATURE_CONFIRMED && $this->iva_nature !== null;
    }
}
