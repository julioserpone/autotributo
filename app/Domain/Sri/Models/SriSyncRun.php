<?php

declare(strict_types=1);

namespace App\Domain\Sri\Models;

use App\Domain\Companies\Models\Company;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Events\SriSyncProgressUpdated;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Ejecución de una descarga del robot para una empresa y un rango de fechas.
 *
 * El estado se mueve con transiciones explícitas; un run final no se reabre
 * por un callback o reintento tardío.
 *
 * @property int<1, max> $id
 * @property string $public_id
 * @property int $tenant_id
 * @property int $company_id
 * @property int|null $requested_by
 * @property SriSyncRunStatus $status
 * @property Carbon $date_from
 * @property Carbon $date_to
 * @property list<string> $periods
 * @property list<string> $document_types
 * @property SriSyncFlow $flow
 * @property list<string>|null $issued_states
 * @property string $idempotency_key
 * @property string|null $lambda_request_id
 * @property string|null $callback_event_id
 * @property string|null $manifest_event_id
 * @property Carbon|null $manifest_generated_at
 * @property string|null $s3_prefix
 * @property array<string, int>|null $totals
 * @property string|null $error_code
 * @property string|null $error_message
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 */
final class SriSyncRun extends Model
{
    use BelongsToTenant;

    protected $table = 'sri_sync_runs';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'status' => SriSyncRunStatus::class,
        'date_from' => 'date',
        'date_to' => 'date',
        'periods' => 'array',
        'document_types' => 'array',
        'flow' => SriSyncFlow::class,
        'issued_states' => 'array',
        'totals' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'manifest_generated_at' => 'datetime',
        'force' => 'boolean',
    ];

    protected static function booted(): void
    {
        self::creating(function (self $run): void {
            if (blank($run->public_id)) {
                $run->public_id = (string) Str::ulid();
            }

            $run->flow ??= SriSyncFlow::Received;
        });

        self::saved(function (self $run): void {
            if (app()->environment('testing')) {
                return;
            }

            broadcast(new SriSyncProgressUpdated($run));
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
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
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return HasMany<SriSyncRunFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(SriSyncRunFile::class, 'run_id');
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * Porcentaje procesado sobre los documentos encontrados.
     *
     * `null` cuando el robot todavía no reportó cuántos documentos hay. Un run
     * activo se queda en 99 aunque ya haya procesado todas las claves: el 100
     * se reserva para el veredicto final.
     */
    public function progressPercentage(): ?float
    {
        $totals = $this->totals ?? [];
        $found = (int) ($totals['found'] ?? 0);

        if ($found <= 0) {
            return null;
        }

        $processed = (int) ($totals['imported'] ?? 0)
            + (int) ($totals['updated'] ?? 0)
            + (int) ($totals['skipped'] ?? 0)
            + (int) ($totals['failed'] ?? 0);

        $percentage = ($processed / $found) * 100;

        return round(min($this->isActive() ? 99 : 100, $percentage), 1);
    }

    public function transitionTo(SriSyncRunStatus $next): void
    {
        if (! $this->status->canTransitionTo($next)) {
            throw new InvalidArgumentException(
                "Transición de sincronización no permitida: {$this->status->value} → {$next->value}.",
            );
        }

        $this->status = $next;

        if ($next->isFinal()) {
            $this->finished_at ??= now();
        }

        $this->save();
    }

    public function markInvoking(?string $requestId, ?string $eventId = null): void
    {
        $this->lambda_request_id = $requestId;

        if ($eventId !== null && $eventId !== '') {
            $this->callback_event_id = $eventId;
        }

        $this->started_at ??= now();
        $this->transitionTo(SriSyncRunStatus::Invoking);
    }

    public function markFailed(string $code, string $message): void
    {
        if ($this->status->isFinal()) {
            return;
        }

        $this->error_code = $code;
        $this->error_message = $message;
        $this->transitionTo(SriSyncRunStatus::Failed);
    }

    public function cancel(): bool
    {
        if ($this->status->isFinal()) {
            return false;
        }

        $this->transitionTo(SriSyncRunStatus::Cancelled);

        return true;
    }
}
