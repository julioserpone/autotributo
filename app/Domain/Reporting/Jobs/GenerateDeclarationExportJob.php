<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Jobs;

use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Reporting\Models\Export;
use App\Domain\Reporting\Services\DeclarationExcelBuilder;
use App\Domain\Reporting\Services\DeclarationPdfRenderer;
use App\Domain\Reporting\Support\DeclarationExportName;
use App\Domain\Tenancy\Jobs\Concerns\TenantAware;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Genera el PDF o Excel de una declaración en la cola `reports` (F5-08).
 *
 * El job se identifica por el id de `exports`, no por el payload: el worker
 * reactiva el tenant con `TenantAware`, lee la declaración inmutable y guarda
 * el artefacto en el disco privado del tenant. Si falla, la fila queda en
 * `failed` con un motivo legible y el error no se filtra al cliente.
 */
final class GenerateDeclarationExportJob implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly int $exportId)
    {
        $this->onQueue('reports');
    }

    public static function forExport(Export $export): self
    {
        return new self($export->id);
    }

    protected function handleInTenant(TenantContext $context): void
    {
        $export = Export::query()->find($this->exportId);

        if (! $export instanceof Export) {
            Log::warning('exportación sin registro en el tenant activo', [
                'export_id' => $this->exportId,
                'tenant_id' => $context->id(),
            ]);

            return;
        }

        if ($export->status === Export::STATUS_COMPLETED) {
            return;
        }

        $export->forceFill([
            'status' => Export::STATUS_PROCESSING,
            'started_at' => Carbon::now(),
            'error' => null,
        ])->save();

        try {
            $declaration = TaxDeclaration::query()->find($export->tax_declaration_id);

            if (! $declaration instanceof TaxDeclaration) {
                throw new RuntimeException('La declaración de la exportación ya no existe.');
            }

            [$binary, $extension, $mimeType] = $this->generate($declaration, $export);

            if ($binary === '') {
                throw new RuntimeException('El generador devolvió un archivo vacío.');
            }

            $filename = DeclarationExportName::for($declaration, $extension);
            $path = sprintf(
                'declarations/%s/%d/%02d/%s',
                $declaration->form_code,
                (int) $declaration->year,
                (int) $declaration->month,
                $filename,
            );

            $disk = Storage::disk($export->disk);

            if (! $disk->put($path, $binary)) {
                throw new RuntimeException('No se pudo escribir el archivo de exportación.');
            }

            $completedAt = Carbon::now();
            $ttlMinutes = max(1, (int) config('reports.signed_url_ttl_minutes', 30));

            $export->forceFill([
                'status' => Export::STATUS_COMPLETED,
                'path' => $path,
                'filename' => $filename,
                'mime_type' => $mimeType,
                'size' => strlen($binary),
                'checksum' => hash('sha256', $binary),
                'expires_at' => $completedAt->copy()->addMinutes($ttlMinutes),
                'completed_at' => $completedAt,
                'error' => null,
            ])->save();

            $column = $extension === 'pdf' ? 'pdf_path' : 'xlsx_path';
            $declaration->forceFill([$column => $path])->save();
        } catch (Throwable $exception) {
            $export->forceFill([
                'status' => Export::STATUS_FAILED,
                'error' => mb_substr($exception->getMessage() !== '' ? $exception->getMessage() : 'Error al generar la exportación.', 0, 500),
            ])->save();

            Log::warning('falló la generación de exportación', [
                'export_id' => $export->public_id,
                'tenant_id' => $context->id(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function generate(TaxDeclaration $declaration, Export $export): array
    {
        if ($export->type === Export::TYPE_DECLARATION_PDF) {
            $rendered = app(DeclarationPdfRenderer::class)->render($declaration);

            return [
                $rendered['pdf'],
                'pdf',
                'application/pdf',
            ];
        }

        if ($export->type === Export::TYPE_DECLARATION_XLSX) {
            $built = app(DeclarationExcelBuilder::class)->build($declaration);

            return [
                $built['binary'],
                'xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ];
        }

        throw new RuntimeException(sprintf('Tipo de exportación no soportado: %s', $export->type));
    }
}
