<?php

declare(strict_types=1);

namespace App\Domain\Sri\Data;

use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;

final readonly class SriIssuedPeriodBatch
{
    /**
     * @param  list<SriIssuedReportRow>  $rows
     * @param  list<string>  $missingAccessKeys
     * @param  list<string>  $unlistedAccessKeys
     * @param  list<string>  $invalidRows
     */
    public function __construct(
        public string $period,
        public SriDocumentType $documentType,
        public SriIssuedStatus $status,
        public array $rows,
        public array $missingAccessKeys = [],
        public array $unlistedAccessKeys = [],
        public array $invalidRows = [],
    ) {}

    public function isConsistent(): bool
    {
        return $this->missingAccessKeys === []
            && $this->unlistedAccessKeys === []
            && $this->invalidRows === [];
    }
}
