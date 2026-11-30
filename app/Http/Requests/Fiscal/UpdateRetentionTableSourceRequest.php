<?php

declare(strict_types=1);

namespace App\Http\Requests\Fiscal;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateRetentionTableSourceRequest extends FormRequest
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
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'sheet' => ['nullable', 'string', 'max:64'],
        ];
    }
}
