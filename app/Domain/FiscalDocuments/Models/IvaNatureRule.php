<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\FiscalDocuments\Enums\IvaNatureMatchType;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Regla del tenant que asigna una naturaleza IVA a líneas que coinciden.
 *
 * `direction` es la dirección comercial (`sales`/`purchases`) y `pattern` se
 * guarda normalizado para que la identidad sea estable. Una regla se crea
 * explícitamente desde la revisión o desde el panel de reglas; nunca se
 * deriva del código de porcentaje del XML.
 */
final class IvaNatureRule extends Model
{
    use BelongsToTenant;

    protected $table = 'iva_nature_rules';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'match_type' => IvaNatureMatchType::class,
        'is_active' => 'boolean',
        'created_by' => 'integer',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
