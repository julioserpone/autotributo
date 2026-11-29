<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use Illuminate\Foundation\Http\FormRequest;

final class CopyRetentionTableRequest extends FormRequest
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
            'source_table_id' => ['required', 'integer', 'exists:retention_rate_tables,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'name' => ['nullable', 'string', 'max:160'],
        ];
    }
}
