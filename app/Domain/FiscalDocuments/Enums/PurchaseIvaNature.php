<?php

declare(strict_types=1);

namespace App\Domain\FiscalDocuments\Enums;

/**
 * Naturaleza IVA de una línea de compra (F5-09c).
 *
 * El derecho a crédito, el activo fijo, la importación y RIMPE son valores
 * explícitos capturados y confirmados por una persona: el código de tarifa
 * ATS no los determina.
 */
enum PurchaseIvaNature: string
{
    case GeneralWithCredit = 'general_with_credit';
    case FivePercentWithCredit = 'five_percent_with_credit';
    case GeneralWithoutCredit = 'general_without_credit';
    case FixedAssetWithCredit = 'fixed_asset_with_credit';
    case ImportServices = 'import_services';
    case ImportGoods = 'import_goods';
    case ImportFixedAsset = 'import_fixed_asset';
    case ImportZero = 'import_zero';
    case ZeroPercent = 'zero_percent';
    case RimpePopular = 'rimpe_popular';
    case NotObject = 'not_object';
    case Exempt = 'exempt';
    case Reimbursement = 'reimbursement';

    public function label(): string
    {
        return match ($this) {
            self::GeneralWithCredit => 'Gravado general con derecho a crédito',
            self::FivePercentWithCredit => 'Gravado 5 % con derecho a crédito',
            self::GeneralWithoutCredit => 'Gravado general sin derecho a crédito',
            self::FixedAssetWithCredit => 'Activo fijo gravado con derecho a crédito',
            self::ImportServices => 'Importación de servicios',
            self::ImportGoods => 'Importación de bienes',
            self::ImportFixedAsset => 'Importación de activo fijo',
            self::ImportZero => 'Importación 0 %',
            self::ZeroPercent => 'Adquisición 0 %',
            self::RimpePopular => 'RIMPE Negocio Popular',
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
