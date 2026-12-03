<?php

declare(strict_types=1);

namespace App\Domain\Sri\Data;

use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;

final readonly class SriIssuedReportRow
{
    /**
     * @param  array<string, string>  $reportData
     */
    public function __construct(
        public string $accessKey,
        public SriDocumentType $documentType,
        public SriIssuedStatus $status,
        public string $issueDate,
        public ?string $authorizationDate,
        public string $environment,
        public string $establishment,
        public string $emissionPoint,
        public string $sequential,
        public int $subtotalCents,
        public int $taxCents,
        public int $totalCents,
        public ?string $ridePath,
        public array $reportData,
    ) {}
}
