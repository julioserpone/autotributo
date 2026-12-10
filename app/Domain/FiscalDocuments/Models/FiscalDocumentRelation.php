<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Relación entre una nota de crédito/débito y el documento que modifica.
 *
 * La clave de acceso del documento modificado es el identificador estable del
 * SRI: permite cruzar la nota con su factura aunque el número o la fecha no
 * coincidan, base de los ajustes de NC/ND del Formulario 104 (F5-09d).
 */
final class FiscalDocumentRelation extends Model
{
    use BelongsToTenant;

    public const TYPE_CREDIT_NOTE = 'credit_note';

    public const TYPE_DEBIT_NOTE = 'debit_note';

    protected $table = 'fiscal_document_relations';

    /** @var list<string> */
    protected $guarded = [];

    /**
     * @return BelongsTo<FiscalDocument, $this>
     */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class, 'source_fiscal_document_id');
    }
}
