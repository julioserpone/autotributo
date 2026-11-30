<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tarifa concreta de un concepto que se resuelve por caso.
 *
 * Ejemplo: el código ATS `501A` («servicios técnicos a no residentes») admite
 * 3, 5, 8, 10, 15, 25 o 37 %; las tarifas 3 y 8 solo aplican a regalías bajo
 * el CDI con China. La condición se guarda como texto legible, no como regla
 * ejecutable: elegir la tarifa es una decisión del contador en F5-09.
 *
 * @property int $id
 * @property int $retention_rate_id
 * @property string|null $rate
 * @property string|null $condition_key
 * @property string|null $condition_label
 * @property string|null $legal_basis
 * @property int $display_order
 */
final class RetentionRateOption extends Model
{
    protected $table = 'retention_rate_options';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'rate' => 'decimal:6',
        'display_order' => 'integer',
    ];

    /**
     * @return BelongsTo<RetentionRate, $this>
     */
    public function retentionRate(): BelongsTo
    {
        return $this->belongsTo(RetentionRate::class);
    }
}
