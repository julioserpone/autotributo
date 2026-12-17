<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Enums;

/**
 * Resuelve el catálogo de naturaleza IVA según la dirección comercial.
 */
final class IvaNatureCatalog
{
    /**
     * @return class-string<SalesIvaNature|PurchaseIvaNature>
     */
    public static function enumFor(string $direction): string
    {
        return $direction === 'sales' ? SalesIvaNature::class : PurchaseIvaNature::class;
    }

    /**
     * @return list<string>
     */
    public static function valuesFor(string $direction): array
    {
        return $direction === 'sales' ? SalesIvaNature::values() : PurchaseIvaNature::values();
    }

    public static function labelFor(string $direction, string $value): string
    {
        if ($direction === 'sales') {
            return SalesIvaNature::tryFrom($value)?->label() ?? $value;
        }

        return PurchaseIvaNature::tryFrom($value)?->label() ?? $value;
    }

    public static function isValidFor(string $direction, string $value): bool
    {
        return in_array($value, self::valuesFor($direction), true);
    }
}
