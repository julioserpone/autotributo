<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Models;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Exportación asíncrona de una declaración (F5-08).
 *
 * Cada fila sigue una solicitud de PDF o XLSX: `queued` al encolar,
 * `processing` mientras el worker genera el archivo, `completed` cuando el
 * artefacto existe en el disco y `failed` con el motivo legible si algo falla.
 *
 * @property int $id
 * @property string $public_id
 * @property int $tenant_id
 * @property int $company_id
 * @property int $tax_declaration_id
 * @property int|null $user_id
 * @property string $type
 * @property string $status
 * @property string $disk
 * @property string|null $path
 * @property string|null $filename
 * @property string|null $mime_type
 * @property int|null $size
 * @property string|null $checksum
 * @property Carbon|null $expires_at
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class Export extends Model
{
    use BelongsToTenant;

    public const TYPE_DECLARATION_PDF = 'declaration_pdf';

    public const TYPE_DECLARATION_XLSX = 'declaration_xlsx';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'exports';

    /** @var list<string> */
    protected $guarded = [];

    /** @var array<string, string> */
    protected $casts = [
        'size' => 'integer',
        'expires_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        self::creating(function (self $export): void {
            if (blank($export->public_id)) {
                $export->public_id = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED && $this->path !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Extensión/format legible para la API y la UI: `pdf` o `xlsx`. */
    public function format(): string
    {
        return $this->type === self::TYPE_DECLARATION_PDF ? 'pdf' : 'xlsx';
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
    public function declaration(): BelongsTo
    {
        return $this->belongsTo(TaxDeclaration::class, 'tax_declaration_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
