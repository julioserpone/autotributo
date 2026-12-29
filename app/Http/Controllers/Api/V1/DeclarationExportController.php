<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Reporting\Actions\RequestDeclarationExport;
use App\Domain\Reporting\Models\Export;
use App\Domain\Tenancy\Permissions\RolePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\StoreDeclarationExportRequest;
use App\Models\User;
use App\Support\Http\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exportaciones PDF/Excel de declaraciones (F5-08 / US-27).
 *
 * - `POST .../declarations/{declaration}/exports` encola la generación en la
 *   cola `reports` y devuelve 202.
 * - `GET .../exports/{export}` permite consultar el estado y obtener la URL
 *   firmada cuando el artefacto está listo.
 * - `GET /api/v1/exports/{export}/download` sirve el archivo por URL firmada
 *   con expiración (`signed`), sin confiar en el nombre del archivo.
 */
final class DeclarationExportController extends Controller
{
    public function store(
        StoreDeclarationExportRequest $request,
        Company $company,
        TaxDeclaration $declaration,
        RequestDeclarationExport $requestExport,
    ): JsonResponse {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $validated = $request->validated();
        $export = $requestExport->handle(
            $company,
            $declaration,
            $user,
            (string) $validated['format'],
        );

        return response()->json(['data' => $this->payload($export)], 202);
    }

    public function show(Company $company, TaxDeclaration $declaration, Export $export): JsonResponse
    {
        abort_unless(RolePermissions::sameTenant($company), 404);
        abort_unless((int) $declaration->company_id === (int) $company->id, 404);
        abort_unless((int) $export->tax_declaration_id === (int) $declaration->id, 404);

        Gate::authorize('export', $declaration);

        return response()->json(['data' => $this->payload($export)]);
    }

    public function download(Request $request, Export $export): StreamedResponse|JsonResponse
    {
        $declaration = $export->declaration;

        abort_unless($declaration instanceof TaxDeclaration, 404);
        abort_unless(RolePermissions::sameTenant($declaration), 404);

        Gate::authorize('export', $declaration);

        if (! $export->isCompleted()) {
            return ProblemDetails::conflict(
                'export-not-ready',
                'La exportación todavía no está lista para descargar.',
            );
        }

        if ($export->expires_at === null || $export->expires_at->isPast()) {
            return ProblemDetails::make(
                410,
                'export-expired',
                'Exportación expirada',
                'La URL firmada expiró. Solicita una nueva exportación para descargar el archivo.',
            );
        }

        $disk = Storage::disk($export->disk);
        $path = (string) $export->path;

        abort_if($path === '' || ! $disk->exists($path), 404);

        $filename = $export->filename ?? basename($path);

        return $disk->download($path, $filename, [
            'Content-Type' => $export->mime_type ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Export $export): array
    {
        $completed = $export->isCompleted();
        $expired = $export->expires_at !== null && $export->expires_at->isPast();
        $downloadUrl = $completed && ! $expired && $export->expires_at !== null
            ? URL::temporarySignedRoute(
                'api.v1.exports.download',
                $export->expires_at,
                ['export' => $export->public_id],
            )
            : null;

        return [
            'id' => $export->public_id,
            'declaration_id' => (int) $export->tax_declaration_id,
            'type' => $export->type,
            'format' => $export->format(),
            'status' => $export->status,
            'filename' => $export->filename,
            'mime_type' => $export->mime_type,
            'size' => $export->size,
            'checksum' => $export->checksum,
            'error' => $export->error,
            'expired' => $expired,
            'expires_at' => $export->expires_at?->toIso8601String(),
            'download_url' => $downloadUrl,
            'created_at' => $export->created_at?->toIso8601String(),
            'updated_at' => $export->updated_at?->toIso8601String(),
            'completed_at' => $export->completed_at?->toIso8601String(),
        ];
    }
}
