<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Support;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Reporting\Models\Export;
use InvalidArgumentException;

/**
 * Nombre predecible de los archivos exportados (US-27).
 *
 * `104-{RUC}-{YYYY-MM}-v{n}.pdf` para PDF y la misma base con `.xlsx` para
 * Excel. El nombre no depende del usuario ni del momento de generación, así
 * que dos exportaciones de la misma versión se reconocen entre sí.
 */
final class DeclarationExportName
{
    public static function make(
        string $formCode,
        string $ruc,
        int $year,
        int $month,
        int $version,
        string $extension,
    ): string {
        $extension = strtolower(ltrim($extension, '.'));

        if (! in_array($extension, ['pdf', 'xlsx'], true)) {
            throw new InvalidArgumentException(sprintf('Extensión de exportación no soportada: %s', $extension));
        }

        $digits = preg_replace('/\D+/', '', $ruc) ?? '';

        if ($digits === '') {
            throw new InvalidArgumentException('El RUC de la empresa es obligatorio para nombrar la exportación.');
        }

        return sprintf(
            '%s-%s-%04d-%02d-v%d.%s',
            $formCode,
            $digits,
            max(1, min(9999, $year)),
            max(1, min(12, $month)),
            max(1, $version),
            $extension,
        );
    }

    public static function for(TaxDeclaration $declaration, string $extension): string
    {
        $payload = is_array($declaration->payload) ? $declaration->payload : [];
        $company = is_array($payload['company'] ?? null) ? $payload['company'] : [];
        $ruc = $company['ruc'] ?? null;

        if (! is_string($ruc) || trim($ruc) === '') {
            $model = $declaration->company;
            $ruc = $model instanceof Company ? $model->ruc : '';
        }

        return self::make(
            $declaration->form_code,
            $ruc,
            (int) $declaration->year,
            (int) $declaration->month,
            (int) $declaration->version,
            $extension,
        );
    }

    /** Convierte el formato de la API (`pdf`/`xlsx`) en el tipo de fila `exports.type`. */
    public static function typeForFormat(string $format): string
    {
        return match (strtolower($format)) {
            'pdf' => Export::TYPE_DECLARATION_PDF,
            'xlsx' => Export::TYPE_DECLARATION_XLSX,
            default => throw new InvalidArgumentException(sprintf('Formato de exportación no soportado: %s', $format)),
        };
    }
}
