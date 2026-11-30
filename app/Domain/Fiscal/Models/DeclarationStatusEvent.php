<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Transición registrada del ciclo de vida de una declaración (F5-05).
 *
 * Es append-only: no se edita ni se borra, para que el historial sea evidencia
 * auditable de quién aprobó, presentó o pidió cambios.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $tax_declaration_id
 * @property DeclarationStatus|null $from_status
 * @property DeclarationStatus $to_status
 * @property string|null $reason
 * @property int|null $user_id
 * @property Carbon|null $created_at
 */
final class DeclarationStatusEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $table = 'declaration_status_events';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'from_status' => DeclarationStatus::class,
        'to_status' => DeclarationStatus::class,
    ];

    /**
     * @return BelongsTo<TaxDeclaration, $this>
     */
    public function declaration(): BelongsTo
    {
        return $this->belongsTo(TaxDeclaration::class, 'tax_declaration_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
