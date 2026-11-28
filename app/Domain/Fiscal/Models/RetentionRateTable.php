<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Publicación de una tabla de porcentajes de retención (ADR-0010).
 *
 * La tabla es la unidad de parametrización: la contadora carga una publicación,
 * la activa manualmente y el sistema resuelve la tarifa por la fecha del
 * documento. Una tabla por mes, año y tipo de impuesto.
 *
 * @property int $id
 * @property RetentionTaxType $tax_type
 * @property string $name
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property RetentionTableStatus $status
 * @property int $revision
 * @property Carbon|null $published_at
 * @property string|null $source_file_name
 * @property string|null $source_checksum
 * @property int $row_count
 * @property int|null $imported_by
 * @property Carbon|null $imported_at
 * @property int|null $activated_by
 * @property Carbon|null $activated_at
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class RetentionRateTable extends Model
{
    protected $table = 'retention_rate_tables';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'tax_type' => RetentionTaxType::class,
        'effective_from' => 'date',
        'effective_to' => 'date',
        'status' => RetentionTableStatus::class,
        'published_at' => 'date',
        'imported_at' => 'datetime',
        'activated_at' => 'datetime',
        'row_count' => 'integer',
        'revision' => 'integer',
    ];

    /**
     * @return HasMany<RetentionRate, $this>
     */
    public function rates(): HasMany
    {
        return $this->hasMany(RetentionRate::class)->orderBy('code');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', RetentionTableStatus::Active->value);
    }

    /**
     * Tabla activa cuya vigencia contiene la fecha indicada.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForDate(Builder $query, Carbon|string $date): Builder
    {
        $on = $date instanceof Carbon ? $date->toDateString() : $date;

        return $query
            ->where('status', RetentionTableStatus::Active->value)
            ->where('effective_from', '<=', $on)
            ->where(function (Builder $nested) use ($on): void {
                $nested->whereNull('effective_to')->orWhere('effective_to', '>=', $on);
            });
    }

    public function coversDate(Carbon|string $date): bool
    {
        $on = $date instanceof Carbon ? $date->copy()->startOfDay() : Carbon::parse($date)->startOfDay();
        $from = $this->effective_from->copy()->startOfDay();

        if ($on->lt($from)) {
            return false;
        }

        return $this->effective_to === null || $on->lte($this->effective_to->copy()->startOfDay());
    }
}
