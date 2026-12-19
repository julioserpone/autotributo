/**
 * Catálogo de naturaleza IVA por línea (F5-09c).
 *
 * Réplica de los enums PHP `SalesIvaNature` y `PurchaseIvaNature`: el valor
 * confirmado es una decisión humana explícita y nunca se infiere del código
 * de porcentaje ni de la tarifa.
 */
export interface IvaNatureOption {
    value: string;
    label: string;
}

export type IvaDirection = 'sales' | 'purchases';

export const SALES_IVA_NATURES: IvaNatureOption[] = [
    { value: 'general', label: 'Gravado general' },
    { value: 'five_percent', label: 'Gravado 5 %' },
    { value: 'zero_with_credit', label: '0 % con derecho a crédito' },
    { value: 'zero_without_credit', label: '0 % sin derecho a crédito' },
    { value: 'fixed_asset_general', label: 'Activo fijo gravado general' },
    { value: 'fixed_asset_zero_with_credit', label: 'Activo fijo 0 % con derecho a crédito' },
    { value: 'fixed_asset_zero_without_credit', label: 'Activo fijo 0 % sin derecho a crédito' },
    { value: 'export_goods', label: 'Exportación de bienes' },
    { value: 'export_services', label: 'Exportación de servicios' },
    { value: 'not_object', label: 'No objeto de IVA' },
    { value: 'exempt', label: 'Exento de IVA (SOFA)' },
    { value: 'reimbursement', label: 'Reembolso como intermediario' },
];

export const PURCHASE_IVA_NATURES: IvaNatureOption[] = [
    { value: 'general_with_credit', label: 'Gravado general con derecho a crédito' },
    { value: 'five_percent_with_credit', label: 'Gravado 5 % con derecho a crédito' },
    { value: 'general_without_credit', label: 'Gravado general sin derecho a crédito' },
    { value: 'fixed_asset_with_credit', label: 'Activo fijo gravado con derecho a crédito' },
    { value: 'import_services', label: 'Importación de servicios' },
    { value: 'import_goods', label: 'Importación de bienes' },
    { value: 'import_fixed_asset', label: 'Importación de activo fijo' },
    { value: 'import_zero', label: 'Importación 0 %' },
    { value: 'zero_percent', label: 'Adquisición 0 %' },
    { value: 'rimpe_popular', label: 'RIMPE Negocio Popular' },
    { value: 'not_object', label: 'No objeto de IVA' },
    { value: 'exempt', label: 'Exento de IVA (SOFA)' },
    { value: 'reimbursement', label: 'Reembolso como intermediario' },
];

export function ivaNatureOptions(direction: IvaDirection): IvaNatureOption[] {
    return direction === 'sales' ? SALES_IVA_NATURES : PURCHASE_IVA_NATURES;
}

export function ivaNatureLabel(direction: IvaDirection, value: string | null): string | null {
    if (value === null || value === '') {
        return null;
    }

    return ivaNatureOptions(direction).find((option) => option.value === value)?.label ?? value;
}

/**
 * Dirección comercial de un comprobante, alineada con
 * `SriDocumentType::tradeDirection` en el backend.
 */
export function tradeDirection(documentType: string, direction: string): IvaDirection {
    if (documentType === '03') {
        return 'purchases';
    }

    if (documentType === '07') {
        return direction === 'issued' ? 'purchases' : 'sales';
    }

    return direction === 'issued' ? 'sales' : 'purchases';
}
