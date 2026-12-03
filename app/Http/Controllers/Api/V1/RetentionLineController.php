<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\FiscalDocuments\Actions\AssignRetentionLineCode;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Http\Controllers\Controller;
use App\Http\Requests\FiscalDocuments\AssignRetentionLineCodeRequest;
use App\Http\Resources\RetentionLineResource;

final class RetentionLineController extends Controller
{
    public function update(
        AssignRetentionLineCodeRequest $request,
        FiscalDocument $fiscal_document,
        RetentionLine $retention_line,
        AssignRetentionLineCode $assignRetentionLineCode,
    ): RetentionLineResource {
        $line = $assignRetentionLineCode->handle(
            $fiscal_document,
            $retention_line,
            (string) $request->validated('retention_code'),
        );

        return new RetentionLineResource($line);
    }
}
