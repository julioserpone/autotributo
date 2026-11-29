<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use Illuminate\Foundation\Http\FormRequest;

final class PreviewRetentionTableRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:10240'],
            'tax_type' => ['required', 'string', 'in:IR,IVA'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'baseline_table_id' => ['nullable', 'integer', 'exists:retention_rate_tables,id'],
            'sheet' => ['nullable', 'string', 'max:64'],
        ];
    }
}
