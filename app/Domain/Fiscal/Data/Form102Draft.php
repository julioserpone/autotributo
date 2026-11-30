<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Data;

final readonly class Form102Draft
{
    public const STATUS_DRAFT = 'draft';

    public const FORM_CODE = '102';

    /**
     * @param  array{public_id: string, legal_name: string, ruc: string}  $company
     * @param  array{form_code: string, year: int, dependents: int}  $period
     * @param  array{draft: bool, editable: bool, source: string, requires_signoff: bool, notice: string}  $status
     * @param  list<array{category_code: string, category_name: string, total_cents: int, documents_count: int}>  $lines
     * @param  array{global_cap_cents: int, global_total_cents: int, excess_cents: int, catastrophic_cap_cents: int, baskets: int|null}  $caps
     */
    public function __construct(
        public array $company,
        public array $period,
        public array $status,
        public array $lines,
        public array $caps,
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
            'caps' => $this->caps,
        ];
    }
}
