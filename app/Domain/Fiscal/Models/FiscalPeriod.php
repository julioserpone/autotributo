<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Período fiscal de una empresa, con su estado de cierre.
 *
 * `month` es el mes de inicio: para un período semestral vale 1 (enero-junio)
 * o 7 (julio-diciembre) y para uno anual vale 1. El rango de fechas se deriva
 * de `period_kind`, no se guarda duplicado.
 *
 * `aggregation_status` registra el último intento de recálculo de
 * `period_aggregates` (F5-07a): un período con `failed` no es un período sin
 * comprobantes.
 */
final class FiscalPeriod extends Model
{
    use BelongsToTenant;

    public const AGGREGATION_PENDING = 'pending';

    public const AGGREGATION_COMPLETED = 'completed';

    public const AGGREGATION_FAILED = 'failed';

    protected $table = 'fiscal_periods';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'period_kind' => PeriodKind::class,
        'opened_at' => 'datetime',
        'locked_at' => 'datetime',
        'aggregation_attempts' => 'integer',
        'aggregated_at' => 'datetime',
    ];

    public function kind(): PeriodKind
    {
        return $this->period_kind instanceof PeriodKind
            ? $this->period_kind
            : PeriodKind::fromValue((string) $this->getRawOriginal('period_kind'));
    }

    /** Primer día del período, según su periodicidad. */
    public function startsAt(): Carbon
    {
        return Carbon::createFromDate((int) $this->year, $this->kind()->startMonth((int) $this->month), 1)->startOfDay();
    }

    /** Último día del período, según su periodicidad. */
    public function endsAt(): Carbon
    {
        return Carbon::createFromDate((int) $this->year, $this->kind()->endMonth((int) $this->month), 1)->endOfMonth();
    }

    public function label(): string
    {
        return $this->kind()->labelFor((int) $this->year, (int) $this->month);
    }

    public function containsDate(Carbon|string $date): bool
    {
        $day = $date instanceof Carbon ? $date->copy()->startOfDay() : Carbon::parse($date)->startOfDay();

        return $day->betweenIncluded($this->startsAt(), $this->endsAt());
    }

    /**
     * Marca el período como agregado con éxito.
     */
    public function markAggregated(): void
    {
        $this->forceFill([
            'aggregation_status' => self::AGGREGATION_COMPLETED,
            'aggregation_error' => null,
            'aggregation_attempts' => ((int) $this->aggregation_attempts) + 1,
            'aggregated_at' => now(),
        ])->save();
    }

    /**
     * Marca el período como fallido conservando el motivo para la UI.
     */
    public function markAggregationFailed(string $reason): void
    {
        $this->forceFill([
            'aggregation_status' => self::AGGREGATION_FAILED,
            'aggregation_error' => Str::limit($reason, 480),
            'aggregation_attempts' => ((int) $this->aggregation_attempts) + 1,
        ])->save();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    /**
     * @return HasMany<PeriodAggregate, $this>
     */
    public function aggregates(): HasMany
    {
        return $this->hasMany(PeriodAggregate::class, 'fiscal_period_id');
    }
}
