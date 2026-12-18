import type { CommandPaletteItem, NavigationMenuItem } from '@nuxt/ui';

/**
 * Navegación lateral de la aplicación.
 *
 * Vive fuera de los componentes para que la barra lateral y la paleta de
 * comandos (⌘K) compartan exactamente las mismas entradas. Los ítems marcados
 * como `soon` se muestran deshabilitados con la etiqueta «Pronto».
 */
export interface AppNavItem {
    label: string;
    icon: string;
    route?: string;
    /** Subentradas del menú (por ejemplo, «Declaraciones» agrupa 104, 103 y 102/101). */
    children?: AppNavItem[];
    soon?: boolean;
}

export const primaryNav: AppNavItem[] = [
    { label: 'Panel', icon: 'i-lucide-layout-dashboard', route: 'dashboard' },
    { label: 'Comprobantes', icon: 'i-lucide-file-text', route: 'fiscal_documents' },
    { label: 'Declaraciones', icon: 'i-lucide-file-stack', children: [
        { label: 'Formulario 104', icon: 'i-lucide-chart-column', route: 'form-104' },
        { label: 'Formulario 103', icon: 'i-lucide-receipt', route: 'form-103' },
        { label: 'Formulario 102/101', icon: 'i-lucide-user', route: 'form-102' },
    ] },
    { label: 'Hallazgos', icon: 'i-lucide-shield-alert', route: 'fiscal-findings' },
    { label: 'Validación contable', icon: 'i-lucide-clipboard-check', route: 'fiscal-signoffs' },
    { label: 'Tabla de porcentajes', icon: 'i-lucide-percent', route: 'retention-tables' },
    { label: 'Contribuyentes', icon: 'i-lucide-building-2', route: 'companies' },
    { label: 'Revisión de clasificación', icon: 'i-lucide-tags', route: 'classifications' },
    { label: 'Reglas de naturaleza IVA', icon: 'i-lucide-list-checks', route: 'iva-nature-rules' },
    { label: 'Sincronización SRI', icon: 'i-lucide-refresh-cw', route: 'sync' },
];

export const systemNav: AppNavItem[] = [
    { label: 'Seguridad (2FA)', icon: 'i-lucide-shield-check', route: 'two-factor-setup' },
    { label: 'Equipo e invitaciones', icon: 'i-lucide-users', route: 'invitations' },
    { label: 'Firma electrónica (.p12)', icon: 'i-lucide-key-round', soon: true },
    { label: 'Configuración', icon: 'i-lucide-settings', soon: true },
];

function toNavigationItem(item: AppNavItem): NavigationMenuItem {
    return {
        label: item.label,
        icon: item.icon,
        ...(item.route !== undefined ? { to: { name: item.route } } : {}),
        ...(item.children !== undefined && item.children.length > 0
            ? { children: item.children.map(toNavigationItem) }
            : {}),
        ...(item.soon === true ? { disabled: true, badge: 'Pronto' } : {}),
    };
}

function toPaletteItem(item: AppNavItem): CommandPaletteItem {
    return {
        label: item.label,
        icon: item.icon,
        ...(item.route !== undefined ? { to: { name: item.route } } : {}),
    };
}

export const primaryMenu: NavigationMenuItem[] = primaryNav.map(toNavigationItem);
export const systemMenu: NavigationMenuItem[] = systemNav.map(toNavigationItem);

/** Grupos de la paleta de comandos: solo entradas navegables. */
export const navigationGroups = [
    {
        id: 'plataforma',
        label: 'Plataforma tributaria',
        items: primaryNav
            .flatMap((item) => (item.children !== undefined && item.children.length > 0 ? item.children : [item]))
            .filter((item) => item.route !== undefined)
            .map(toPaletteItem),
    },
    {
        id: 'sistema',
        label: 'Sistema',
        items: systemNav.filter((item) => item.route !== undefined).map(toPaletteItem),
    },
];
