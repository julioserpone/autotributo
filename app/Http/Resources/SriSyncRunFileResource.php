<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Sri\Models\SriSyncRunFile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Archivo asociado a un run de sincronización (F2-09a).
 *
 * Expone el estado por archivo para que el monitor muestre qué documentos
 * fallaron y por qué, sin filtrar la clave de acceso completa.
 *
 * @property-read SriSyncRunFile $resource
 */
final class SriSyncRunFileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $file = $this->resource;

        return [
            'id' => (int) $file->id,
            'file_name' => $this->displayFileName($file->file_name),
            'document_number' => $this->documentNumber($file->file_name),
            'file_kind' => $this->fileKind($file->file_name),
            'checksum' => $file->checksum,
            'document_type' => $file->document_type?->value,
            'status' => $file->status->value,
            'error_code' => $file->error_code,
            'error_message' => $file->error_message,
            'import_outcome' => $file->import_outcome?->value,
            'source' => $file->source,
            'processed_at' => $file->processed_at?->toIso8601String(),
        ];
    }

    private function displayFileName(?string $fileName): ?string
    {
        return $this->documentNumber($fileName) ?? $fileName;
    }

    private function documentNumber(?string $fileName): ?string
    {
        $name = pathinfo((string) $fileName, PATHINFO_FILENAME);

        if (preg_match('/^\d{49}$/', $name) !== 1) {
            return null;
        }

        return implode('-', [
            substr($name, 24, 3),
            substr($name, 27, 3),
            substr($name, 30, 9),
        ]);
    }

    private function fileKind(?string $fileName): string
    {
        $name = strtolower(basename((string) $fileName));

        if ($name === 'manifest.json') {
            return 'Manifiesto';
        }

        if (str_ends_with($name, '-claves.json')) {
            return 'Índice de claves';
        }

        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'RIDE (PDF)',
            'txt' => 'Resumen TXT',
            'xml' => 'XML',
            'json' => $this->documentNumber($fileName) === null ? 'JSON' : 'Resultado de importación',
            default => 'Archivo',
        };
    }
}
