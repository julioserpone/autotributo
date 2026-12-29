<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Exceptions\DeclarationLifecycleViolation;
use App\Domain\Reporting\Models\Export;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Declaración tributaria versionada (F5-02 y F5-05).
 *
 * Guarda una foto del formulario calculado en `payload` y su `checksum`. El
 * ciclo de vida es `draft → in_review → approved → filed`; una declaración
 * aprobada o presentada es inmutable y cualquier cambio genera la versión
 * siguiente, enlazada por `supersedes_id`.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $company_id
 * @property string $form_code
 * @property int $year
 * @property int $month
 * @property PeriodKind $period_kind
 * @property int $version
 * @property DeclarationStatus $status
 * @property array<string, mixed> $payload
 * @property string|null $checksum
 * @property string|null $pdf_path
 * @property string|null $xlsx_path
 * @property int|null $supersedes_id
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $filed_at
 * @property string|null $filed_reference
 * @property Carbon|null $locked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class TaxDeclaration extends Model
{
    use BelongsToTenant;

    protected $table = 'tax_declarations';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'period_kind' => PeriodKind::class,
        'version' => 'integer',
        'status' => DeclarationStatus::class,
        'payload' => 'array',
        'pdf_path' => 'string',
        'xlsx_path' => 'string',
        'approved_at' => 'datetime',
        'filed_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    public function kind(): PeriodKind
    {
        return $this->period_kind instanceof PeriodKind
            ? $this->period_kind
            : PeriodKind::fromValue((string) $this->getRawOriginal('period_kind'));
    }

    public function periodLabel(): string
    {
        return $this->kind()->labelFor((int) $this->year, (int) $this->month);
    }

    /**
     * Una declaración aprobada o presentada solo puede cambiar de estado.
     *
     * El contenido (payload, huella, versión, período) queda congelado: la vía
     * legítima para corregirlo es generar la versión siguiente.
     */
    protected static function booted(): void
    {
        self::updating(function (self $declaration): void {
            $original = DeclarationStatus::from((string) $declaration->getRawOriginal('status'));

            if (! $original->isLocked()) {
                return;
            }

            // Las rutas de exportación son metadatos del artefacto, no del
            // contenido fiscal: se pueden actualizar aunque la declaración
            // esté aprobada o presentada.
            $exportColumns = ['pdf_path', 'xlsx_path'];

            $allowed = $original === DeclarationStatus::Approved
                ? ['status', 'filed_at', 'filed_reference', 'updated_at', ...$exportColumns]
                : ['status', 'updated_at', ...$exportColumns];

            $changed = array_diff(array_keys($declaration->getDirty()), $allowed);

            if ($changed !== []) {
                throw DeclarationLifecycleViolation::immutable($original);
            }
        });
    }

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
    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_id');
    }

    /**
     * @return HasMany<TaxDeclaration, $this>
     */
    public function supersededBy(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_id');
    }

    /**
     * @return HasMany<Export, $this>
     */
    public function exports(): HasMany
    {
        return $this->hasMany(Export::class, 'tax_declaration_id')->orderByDesc('id');
    }

    /**
     * @return HasMany<DeclarationStatusEvent, $this>
     */
    public function statusEvents(): HasMany
    {
        return $this->hasMany(DeclarationStatusEvent::class, 'tax_declaration_id')->orderBy('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isEditable(): bool
    {
        return ! $this->status->isLocked();
    }
}
