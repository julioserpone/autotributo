<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Data;

/**
 * Borrador estructural del Formulario 103 (F5-03).
 *
 * Consolidado mensual de las retenciones practicadas por la empresa (IR e IVA)
 * por código de retención, derivado de los comprobantes de retención emitidos
 * (tipo 07) del período. Es de solo lectura derivada.
 */
final readonly class Form103Draft
{
    public const STATUS_DRAFT = 'draft';

    public const FORM_CODE = '103';

    /**
     * @param  array{public_id: string, legal_name: string, ruc: string}  $company
     * @param  array{form_code: string, year: int, month: int, from: string, to: string, has_period: bool, aggregation_status: string, aggregation_error: string|null, unclassified_retention_lines: int}  $period
     * @param  array{draft: bool, editable: bool, source: string, requires_signoff: bool, notice: string}  $status
     * @param  list<array{tax_type: string, retention_code: string, base_cents: int, retained_cents: int, documents_count: int}>  $lines
     */
    public function __construct(
        public array $company,
        public array $period,
        public array $status,
        public array $lines,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'company' => $this->company,
            'period' => $this->period,
            'status' => $this->status,
            'lines' => $this->lines,
        ];
    }
}
