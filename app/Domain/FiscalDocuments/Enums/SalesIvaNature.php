<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Enums;

/**
 * Naturaleza IVA de una línea de venta (F5-09c).
 *
 * Catálogo separado del de compras: el derecho a crédito y la condición de
 * activo fijo son una decisión humana explícita y no se deducen del código de
 * porcentaje ATS ni de la tarifa. Cada valor mapea a casilleros del 104 sin
 * inferencias.
 */
enum SalesIvaNature: string
{
    case General = 'general';
    case FivePercent = 'five_percent';
    case ZeroWithCredit = 'zero_with_credit';
    case ZeroWithoutCredit = 'zero_without_credit';
    case FixedAssetGeneral = 'fixed_asset_general';
    case FixedAssetZeroWithCredit = 'fixed_asset_zero_with_credit';
    case FixedAssetZeroWithoutCredit = 'fixed_asset_zero_without_credit';
    case ExportGoods = 'export_goods';
    case ExportServices = 'export_services';
    case NotObject = 'not_object';
    case Exempt = 'exempt';
    case Reimbursement = 'reimbursement';

    public function label(): string
    {
        return match ($this) {
            self::General => 'Gravado general',
            self::FivePercent => 'Gravado 5 %',
            self::ZeroWithCredit => '0 % con derecho a crédito',
            self::ZeroWithoutCredit => '0 % sin derecho a crédito',
            self::FixedAssetGeneral => 'Activo fijo gravado general',
            self::FixedAssetZeroWithCredit => 'Activo fijo 0 % con derecho a crédito',
            self::FixedAssetZeroWithoutCredit => 'Activo fijo 0 % sin derecho a crédito',
            self::ExportGoods => 'Exportación de bienes',
            self::ExportServices => 'Exportación de servicios',
            self::NotObject => 'No objeto de IVA',
            self::Exempt => 'Exento de IVA (SOFA)',
            self::Reimbursement => 'Reembolso como intermediario',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
