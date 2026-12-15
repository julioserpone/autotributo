import type {
    Form104Draft,
    Form104Line,
    Form104OfficialGroup,
    Form104OfficialSection,
    Form104PeriodOption,
    PeriodKind,
} from '@/stores/form104';

/**
 * Etiquetas y agrupaciones del borrador del Formulario 104 (F4-09).
 *
 * La estructura de secciones viene del formulario oficial (`official_form`):
 * no se inventa un agrupamiento propio, para que la vista coincida con el XLS
 * que se presentará al SRI.
 */

export type Form104LineState = 'value' | 'zero' | 'signoff' | 'manual' | 'unavailable' | 'overridden';

/**
 * Estado visual de un casillero.
 *
 * `overridden` gana sobre el cálculo: la cifra que se muestra es la que
 * confirmó el contador. `manual` y `unavailable` ganan sobre el resto: si no
 * hay cifra derivada de los comprobantes, la vista no debe mostrar un cero
 * como si fuera un cálculo.
 */
export function form104LineState(line: Form104Line): Form104LineState {
    if (line.overridden) return 'overridden';
    if (line.manual) return 'manual';
    if (line.unavailable) return 'unavailable';
    if (line.data_type === 'rate') return 'value';
    if (line.requires_signoff) return 'signoff';
    if ((line.value_cents ?? 0) === 0) return 'zero';

    return 'value';
}

export const form104StateLabels: Record<Form104LineState, string> = {
    value: 'Calculado',
    zero: 'Sin movimiento',
    signoff: 'Requiere firma',
    manual: 'Entrada manual',
    unavailable: 'Pendiente',
    overridden: 'Confirmado',
};

/**
 * Etiquetas del ciclo de vida de la declaración (F5-05).
 *
 * La API devuelve los estados como identificadores en inglés; la UI siempre
 * los muestra en español.
 */
export const declarationStatusLabels: Record<string, string> = {
    draft: 'Borrador',
    in_review: 'En revisión',
    approved: 'Aprobada',
    filed: 'Presentada',
    superseded: 'Reemplazada',
};

export function declarationStatusLabel(status: string | null | undefined): string {
    if (status === null || status === undefined || status === '') {
        return '—';
    }

    return declarationStatusLabels[status] ?? status;
}

const declarationStatusColors: Record<string, 'neutral' | 'info' | 'success' | 'primary'> = {
    draft: 'neutral',
    in_review: 'info',
    approved: 'success',
    filed: 'primary',
    superseded: 'neutral',
};

/** Color de la insignia de estado de la declaración (tabla y asistente). */
export function declarationStatusColor(
    status: string | null | undefined,
): 'neutral' | 'info' | 'success' | 'primary' {
    if (status === null || status === undefined) {
        return 'neutral';
    }

    return declarationStatusColors[status] ?? 'neutral';
}

const form104StateColors: Record<Form104LineState, 'success' | 'neutral' | 'warning'> = {
    value: 'success',
    zero: 'neutral',
    signoff: 'warning',
    manual: 'neutral',
    unavailable: 'warning',
    overridden: 'success',
};

export function form104StateLabel(line: Form104Line): string {
    return form104StateLabels[form104LineState(line)];
}

export function form104StateColor(line: Form104Line): 'success' | 'neutral' | 'warning' {
    return form104StateColors[form104LineState(line)];
}

/** Una sección del formulario con sus campos, en el orden oficial. */
export interface Form104SectionGroup {
    key: string;
    title: string;
    lines: Form104Line[];
    computed: number;
    pending: number;
}

export const periodKindLabels: Record<PeriodKind, string> = {
    monthly: 'Mensual',
    semestral: 'Semestral',
    annual: 'Anual',
};

export function periodKindLabel(kind: PeriodKind): string {
    return periodKindLabels[kind];
}

/**
 * Opciones de período para el paso 1 del asistente.
 *
 * Mensual ofrece los 12 meses; semestral solo enero y julio (el mes de inicio
 * del período) y anual solo enero. El backend normaliza el mes de todos modos,
 * pero la UI no debe ofrecer combinaciones que no existen en el SRI.
 */
export function periodKindOptions(kind: PeriodKind, year: number): Form104PeriodOption[] {
    if (kind === 'semestral') {
        return [
            { month: 1, label: `Primer semestre ${year}` },
            { month: 7, label: `Segundo semestre ${year}` },
        ];
    }

    if (kind === 'annual') {
        return [{ month: 1, label: `Año ${year}` }];
    }

    return Array.from({ length: 12 }, (_, index) => {
        const date = new Date(year, index, 1);

        return {
            month: index + 1,
            label: date.toLocaleDateString('es-EC', { month: 'long', year: 'numeric' }),
        };
    });
}

/**
 * Mes de inicio del período para una periodicidad.
 *
 * Al cambiar a semestral se conserva el semestre que contiene el mes
 * seleccionado (enero–junio o julio–diciembre); anual siempre empieza en
 * enero. Así noviembre cae en el segundo semestre y no en el primero.
 */
export function startMonthForKind(kind: PeriodKind, month: number): number {
    if (kind === 'semestral') {
        return month <= 6 ? 1 : 7;
    }

    if (kind === 'annual') {
        return 1;
    }

    return month;
}

/** Casilleros visibles de un acordeón, agrupados por bloque y columna. */
export function groupForm104Blocks(
    group: Form104OfficialGroup,
    lines: Form104Line[],
): { key: string; title: string; columns: string[]; lines: Form104Line[] }[] {
    const byField = new Map(lines.map((line) => [line.field, line]));

    return group.blocks.map((block) => ({
        key: block.key,
        title: block.title,
        columns: block.columns,
        lines: block.fields
            .map((field) => byField.get(field))
            .filter((line): line is Form104Line => line !== undefined && line.visible !== false),
    }));
}

export function groupForm104Lines(
    lines: Form104Line[],
    sections: Form104OfficialSection[],
): Form104SectionGroup[] {
    return sections.map((section) => {
        const sectionLines = lines.filter((line) => line.section === section.key);

        return {
            key: section.key,
            title: section.title,
            lines: sectionLines,
            computed: sectionLines.filter((line) => !line.unavailable && !line.manual).length,
            pending: sectionLines.filter((line) => line.unavailable || line.manual).length,
        };
    });
}

/** Valor legible de un casillero, con `—` cuando no hay cifra. */
export function form104Value(line: Form104Line, formatCents: (cents: number) => string): string {
    if (line.data_type === 'rate') {
        return line.rate === null ? '—' : formatPercent(line.rate);
    }

    if (line.value_cents === null) {
        return '—';
    }

    return formatCents(line.value_cents);
}

/**
 * Importe con el formato del formulario del SRI (`2,096.67`).
 *
 * La réplica del 104 mantiene la presentación oficial: separador de miles con
 * coma, decimales con punto y sin símbolo de moneda. El resto de la aplicación
 * sigue usando `formatCents` en formato es-EC.
 */
export function formatSriAmount(cents: number): string {
    return new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(cents / 100);
}

/** Factor o tarifa con cuatro decimales, como el SRI (`0.0000`). */
export function formatSriRate(rate: string | null): string {
    if (rate === null || rate === '') {
        return '—';
    }

    const numeric = Number(rate);

    return Number.isNaN(numeric) ? rate : numeric.toFixed(4);
}

/** Ratio (`0.500000`) → porcentaje con dos decimales (`50,00 %`). */
export function formatPercent(rate: string): string {
    const numeric = Number(rate);

    if (Number.isNaN(numeric)) return rate;

    return `${new Intl.NumberFormat('es-EC', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(numeric * 100)} %`;
}

export function formatFactor(factor: string | null): string {
    return factor === null ? '—' : formatPercent(factor);
}

/** Etiqueta corta para los KPIs de cabecera del borrador. */
export interface Form104Kpis {
    gravadasBaseCents: number;
    ivaVentasCents: number;
    ivaComprasCents: number;
    creditoCents: number;
    retencionesIvaCents: number;
    computedFields: number;
    pendingFields: number;
}

export function form104Kpis(draft: Form104Draft): Form104Kpis {
    const byField = (field: string): number =>
        draft.lines.find((line) => line.field === field)?.value_cents ?? 0;

    return {
        gravadasBaseCents: byField('401'),
        ivaVentasCents: byField('429'),
        ivaComprasCents: byField('529'),
        creditoCents: byField('564'),
        retencionesIvaCents: byField('799'),
        computedFields: draft.lines.filter((line) => !line.unavailable && !line.manual).length,
        pendingFields: draft.lines.filter((line) => line.unavailable || line.manual).length,
    };
}

/**
 * Enlace a la bandeja con los filtros del drill-down de un casillero.
 *
 * La bandeja entiende `company_id` y las fechas; `direction` todavía no es un
 * filtro de la UI, así que no se propaga.
 */
export function form104DrilldownRoute(
    line: Form104Line,
): { name: 'fiscal_documents'; query: Record<string, string> } | null {
    const source = line.sources[0];

    if (source === undefined) return null;

    const query: Record<string, string> = {};

    for (const key of ['date_from', 'date_to', 'company_id'] as const) {
        const value = source.filter[key];

        if (value !== undefined && value !== '') {
            query[key] = value;
        }
    }

    return Object.keys(query).length > 0 ? { name: 'fiscal_documents', query } : null;
}
