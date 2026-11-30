<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Fiscal\Enums\RetentionRateKind;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\Concerns\VersionedCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Concepto de retención en la fuente (IR o IVA) dentro de una tabla publicada.
 *
 * `code` es el **código del Anexo (ATS)** que viaja en el comprobante
 * (`303A`, `314A`, `3440`, `3480`). El campo del Formulario 103 se guarda en
 * `form_103_field` porque la tabla oficial los distingue y un mismo campo
 * agrupa varios códigos.
 *
 * `rate` es nulo cuando la tarifa depende del caso; en ese caso la expresión
 * original queda en `rate_expression` y las opciones en `options()`.
 *
 * @property int $id
 * @property int|null $retention_rate_table_id
 * @property RetentionTaxType $tax_type
 * @property string $code
 * @property string|null $form_103_field
 * @property string|null $rate
 * @property RetentionRateKind $rate_kind
 * @property string|null $rate_expression
 * @property bool $changed_in_publication
 * @property string $label
 * @property string|null $applies_to
 * @property Carbon $valid_from
 * @property Carbon|null $valid_to
 * @property string|null $legal_basis
 * @property string $source
 * @property Carbon|null $published_at
 * @property string|null $checksum
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class RetentionRate extends Model
{
    use VersionedCatalog;

    protected $table = 'retention_rates';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'tax_type' => RetentionTaxType::class,
        'rate_kind' => RetentionRateKind::class,
        'changed_in_publication' => 'boolean',
        'rate' => 'decimal:6',
        'valid_from' => 'date',
        'valid_to' => 'date',
        'published_at' => 'date',
    ];

    /**
     * @return BelongsTo<RetentionRateTable, $this>
     */
    public function table(): BelongsTo
    {
        return $this->belongsTo(RetentionRateTable::class, 'retention_rate_table_id');
    }

    /**
     * @return HasMany<RetentionRateOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(RetentionRateOption::class)->orderBy('display_order');
    }
}
