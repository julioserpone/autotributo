<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use Illuminate\Foundation\Http\FormRequest;

final class StoreRetentionTableRequest extends FormRequest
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
            'tax_type' => ['required', 'string', 'in:IR,IVA'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:160'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'source_file_name' => ['nullable', 'string', 'max:255'],
            'source_checksum' => ['nullable', 'string', 'size:64'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.code' => ['required', 'string', 'max:16'],
            'rows.*.label' => ['required', 'string', 'max:500'],
            'rows.*.form_103_field' => ['nullable', 'string', 'max:64'],
            'rows.*.rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rows.*.kind' => ['nullable', 'string', 'in:fixed,conditional,none'],
            'rows.*.rate_expression' => ['nullable', 'string', 'max:200'],
            'rows.*.changed' => ['nullable', 'boolean'],
            'rows.*.legal_basis' => ['nullable', 'string', 'max:512'],
            'rows.*.options' => ['nullable', 'array'],
            'rows.*.options.*.rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rows.*.options.*.condition_key' => ['nullable', 'string', 'max:32'],
            'rows.*.options.*.condition_label' => ['nullable', 'string', 'max:160'],
            'rows.*.options.*.legal_basis' => ['nullable', 'string', 'max:512'],
        ];
    }
}
