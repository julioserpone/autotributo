<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DeclarationLineEntry extends Model
{
    use BelongsToTenant;

    protected $table = 'declaration_line_entries';

    protected $guarded = [];

    protected $casts = [
        'amount_cents' => 'integer',
        'source_id' => 'integer',
    ];

    /**
     * @return BelongsTo<TaxDeclaration, $this>
     */
    public function declaration(): BelongsTo
    {
        return $this->belongsTo(TaxDeclaration::class, 'tax_declaration_id');
    }
}
