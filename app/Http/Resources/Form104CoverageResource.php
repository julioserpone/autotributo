<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Fiscal\Data\Form104Coverage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Diagnóstico de cobertura del Formulario 104 (F5-09h).
 *
 * Expone solo datos agregados y códigos: no contiene PII ni documentos.
 *
 * @property-read Form104Coverage $resource
 */
final class Form104CoverageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->toArray();
    }
}
