<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Companies\Models\Company;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Declaración tributaria versionada (F5-02).
 *
 * Guarda una foto del formulario calculado en `payload`. El estado y el
 * versionado se usan en F5-05 (ciclo de vida); en esta tarea solo se generan y
 * actualizan borradores (`draft`).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $company_id
 * @property string $form_code
 * @property int $year
 * @property int $month
 * @property int $version
 * @property string $status
 * @property array<string, mixed> $payload
 * @property int|null $previous_declaration_id
 */
final class TaxDeclaration extends Model
{
    use BelongsToTenant;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_FILED = 'filed';

    protected $table = 'tax_declarations';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'version' => 'integer',
        'payload' => 'array',
        'locked_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<TaxDeclaration, $this>
     */
    public function previousDeclaration(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_declaration_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
