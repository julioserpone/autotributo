<?php

declare(strict_types=1);

namespace App\Http\Requests\FiscalDocuments;

use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class AssignRetentionLineCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $document = $this->route('fiscal_document');

        return $user instanceof User
            && $document instanceof FiscalDocument
            && $user->can('update', $document);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'retention_code' => ['required', 'string', 'max:8'],
        ];
    }
}
