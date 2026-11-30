<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Support;

/**
 * Huella estable del contenido de una declaración (F5-05).
 *
 * Se calcula sobre el `payload` persistido con claves ordenadas para que dos
 * generaciones idénticas produzcan el mismo hash y cualquier cambio de una
 * cifra lo altere. Sirve de evidencia en auditoría.
 */
final class DeclarationChecksum
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public static function of(array $payload): string
    {
        $canonical = self::canonicalize($payload);

        return hash('sha256', (string) json_encode(
            $canonical,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * Ordena recursivamente las claves asociativas. Respeta el orden de las
     * listas porque el formulario oficial se publica en su orden.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private static function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }

        return $value;
    }
}
