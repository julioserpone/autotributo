<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Respuestas del cuestionario del paso 2 del 104 (F5-09b).
 *
 * Una fila por empresa y período. `answers` guarda el mapa
 * `pregunta → bool`; las preguntas derivadas se recalculan en cada lectura y
 * las de criterio se conservan. `confirmed_at` distingue el perfil derivado
 * del que confirmó el contador: el borrador puede mostrar el formulario con
 * valores sugeridos, pero la declaración definitiva exige confirmación.
 */
final class IvaDeclarationProfile extends Model
{
    use BelongsToTenant;

    public const SOURCE_DERIVED = 'derived';

    public const SOURCE_CONFIRMED = 'confirmed';

    protected $table = 'iva_declaration_profiles';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'period_kind' => PeriodKind::class,
        'answers' => 'array',
        'confirmed_at' => 'datetime',
    ];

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
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
