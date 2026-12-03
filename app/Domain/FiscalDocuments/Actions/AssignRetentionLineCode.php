<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\ComputePeriodAggregates;
use App\Domain\Fiscal\Actions\ResolveRetentionRate;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Sri\Enums\SriDocumentType;
use Illuminate\Validation\ValidationException;

final readonly class AssignRetentionLineCode
{
    public function __construct(
        private ComputePeriodAggregates $computePeriodAggregates,
        private ResolveRetentionRate $resolveRetentionRate,
    ) {}

    public function handle(FiscalDocument $document, RetentionLine $line, string $code): RetentionLine
    {
        abort_unless(
            $document->document_type === SriDocumentType::Withholding
                && $document->direction === FiscalDocument::DIRECTION_ISSUED
                && $document->status === FiscalDocument::STATUS_AUTHORIZED
                && (int) $line->fiscal_document_id === (int) $document->id,
            404,
        );

        $taxType = RetentionTaxType::tryFrom((string) $line->tax_type);

        if ($taxType === null || $document->issue_date === null) {
            throw ValidationException::withMessages([
                'retention_code' => 'No se pudo determinar el impuesto o la fecha del comprobante.',
            ]);
        }

        $rate = $this->resolveRetentionRate->forDocument($document->issue_date, $taxType, $code);

        if ($rate === null) {
            throw ValidationException::withMessages([
                'retention_code' => 'El código no pertenece a una tabla vigente para el comprobante.',
            ]);
        }

        if ($rate->rate !== null && $this->decimalKey((string) $rate->rate) !== $this->decimalKey((string) $line->rate)) {
            throw ValidationException::withMessages([
                'retention_code' => 'El porcentaje del código no coincide con el porcentaje del RIDE.',
            ]);
        }

        $line->retention_code = $rate->code;
        $line->retention_rate_id = max(0, $rate->id);
        $line->save();

        $company = Company::query()->findOrFail($document->company_id);
        $this->computePeriodAggregates->handle(
            $company,
            (int) $document->issue_date->year,
            (int) $document->issue_date->month,
        );

        return $line->refresh()->load('retentionRate');
    }

    private function decimalKey(string $value): string
    {
        $value = trim($value);

        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value;
    }
}
