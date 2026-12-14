<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Valor confirmado por el contador para un casillero del 104.
 *
 * No reemplaza el cálculo: se aplica sobre el borrador y viaja en el `payload`
 * de la declaración. `reason` es obligatorio porque una cifra fiscal sin
 * justificación no se puede auditar.
 */
final class Form104LineOverride extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'form104_line_overrides';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'period_kind' => PeriodKind::class,
        'value_cents' => 'integer',
        'deleted_at' => 'datetime',
    ];
}
