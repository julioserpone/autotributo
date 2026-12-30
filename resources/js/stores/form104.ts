import { computed, ref } from 'vue';

import { defineStore } from 'pinia';

import { getJson, postJson, putJson, deleteJson } from '@/lib/api';
import { periodKindOptions, startMonthForKind } from '@/lib/form104';

/**
 * Borrador del Formulario 104 (F4-09).
 *
 * El backend devuelve todos los campos del formulario oficial en su orden, con
 * el valor calculado (o `null` cuando el campo no tiene fuente todavía), la
 * marca de `requires_signoff`, la de `manual` y las fuentes para el drill-down.
 */
export interface Form104Source {
    type: string;
    key: string;
    label: string;
    filter: Record<string, string>;
}

export interface Form104Line {
    field: string;
    line_code: string;
    section: string;
    /** Acordeón del asistente al que pertenece el casillero (F5-09b). */
    group?: string;
    /** Bloque dentro del acordeón (para la grilla de columnas). */
    block?: string;
    /** Columna de la grilla: `bruto`, `neto`, `impuesto`, `value`, `rate`. */
    column?: string;
    /** Celdas que ocupa el campo en la grilla. */
    span?: number;
    row?: number;
    /** El cuestionario del paso 2 decide si el casillero se muestra. */
    visible?: boolean;
    label: string;
    data_type: string;
    is_required: boolean;
    value_cents: number | null;
    amount_cents: number | null;
    base_cents: number | null;
    rate: string | null;
    applies_to: string;
    sources: Form104Source[];
    requires_signoff: boolean;
    unavailable: boolean;
    /** Cifra basada en naturaleza IVA parcialmente confirmada (F5-09c). */
    incomplete?: boolean;
    manual: boolean;
    /** Cifra confirmada por el contador; reemplaza el cálculo automático. */
    overridden: boolean;
    /** Arrastre de la declaración cerrada anterior: no se edita en el período (F5-09f). */
    readonly?: boolean;
    /** Hallazgos de validación del SRI que afectan al casillero (F5-09f). */
    validation_errors?: string[];
    override_reason: string | null;
    override: {
        id: number;
        reason: string;
        value_cents: number;
        created_by: number | null;
        updated_by: number | null;
        updated_at: string | null;
    } | null;
    note: string | null;
}

export interface Form104OfficialSection {
    key: string;
    title: string;
}

/** Periodicidad de la declaración del IVA (F5-09g). */
export type PeriodKind = 'monthly' | 'semestral' | 'annual';

export interface Form104PeriodOption {
    month: number;
    label: string;
}

/** Pregunta del cuestionario del paso 2 (F5-09b). */
export interface Form104ProfileQuestion {
    key: string;
    /** Numeración visible del portal (`1`, `1.1`, `1.4.1`…). */
    number?: string;
    /** Pregunta padre cuando es una subpregunta (1.4.1 y 1.4.2 cuelgan de 1.4). */
    parent?: string | null;
    label: string;
    help: string;
    position: number;
    derived: boolean;
    suggested: boolean;
    suggestion: boolean | null;
    mandatory: boolean;
    editable: boolean;
    answer: boolean | null;
    answered: boolean;
}

/** Perfil de la operación del período, con sus respuestas confirmadas. */
export interface Form104Profile {
    period_kind: PeriodKind;
    period_label: string;
    year: number;
    month: number;
    source: 'derived' | 'confirmed';
    confirmed: boolean;
    confirmed_at: string | null;
    confirmed_by: string | null;
    requires_answers: boolean;
    answers: Record<string, boolean>;
    questions: Form104ProfileQuestion[];
}

/** Bloque de la grilla oficial: columnas y casilleros en orden. */
export interface Form104OfficialBlock {
    key: string;
    title: string;
    columns: string[];
    fields: string[];
}

/** Acordeón del formulario oficial, en el orden del portal del SRI. */
export interface Form104OfficialGroup {
    key: string;
    title: string;
    visibility: string | null;
    blocks: Form104OfficialBlock[];
}

/** Columna del formulario oficial: rótulo y subtítulo del encabezado. */
export interface Form104LayoutColumn {
    key: string;
    label: string;
    subtitle: string | null;
}

/**
 * Fila del formulario oficial del SRI.
 *
 * `style` decide el color: `total` naranja, `subtotal` gris claro con la
 * cifra en negrita, `bar` azul oscura, `label` subtítulo sin casillero y
 * `normal` blanca. `muted` reproduce las filas grises del SRI (casilleros
 * autocalculados o que no aplican). `cells` sigue el orden de las columnas
 * del bloque; `null` deja la celda vacía. `hidden_unless_visible` oculta la
 * fila cuando el perfil no habilita sus casilleros.
 */
export interface Form104LayoutRow {
    key: string;
    label: string;
    cells: (string | null)[];
    style: 'normal' | 'total' | 'subtotal' | 'bar' | 'label';
    hint: string | null;
    bold: boolean;
    suggested: boolean;
    indent: boolean;
    muted: boolean;
    hidden_unless_visible: boolean;
    /** Tipo de fila cuanto depende del perfil o del tipo de declaración. */
    visibility?: string | null;
    /** Totales en naranja: el SRI los calcula y no se editan. */
    locked?: boolean;
}

/** Fila de comprobantes: dos pares etiqueta/casillero en la misma línea. */
export interface Form104LayoutCountRow {
    key: string;
    left: { label: string; field: string } | null;
    right: { label: string; field: string } | null;
    muted: boolean;
}

/** Bloque del formulario oficial. `table` son ventas/compras; `single` una columna. */
export interface Form104LayoutBlock {
    key: string;
    title: string | null;
    kind: 'table' | 'single' | 'counts' | 'bars';
    columns: Form104LayoutColumn[];
    rows: (Form104LayoutRow | Form104LayoutCountRow)[];
}

/** Acordeón del formulario oficial con su distribución exacta. */
export interface Form104LayoutGroup {
    key: string;
    title: string;
    note: string | null;
    visibility: string | null;
    blocks: Form104LayoutBlock[];
}

/** Transición registrada del ciclo de vida (F5-05). */
export interface DeclarationStatusEvent {
    from_status: string | null;
    to_status: string;
    reason: string | null;
    user_name: string | null;
    created_at: string | null;
}

export type DeclarationTransition = 'submit' | 'request-changes' | 'approve' | 'file';

/** Declaración persistida y versionada (F5-02/F5-05). */
export interface Form104Declaration {
    id: number;
    form_code: string;
    year: number;
    month: number;
    period_kind: PeriodKind;
    period_label: string;
    version: number;
    status: string;
    status_label: string;
    checksum: string | null;
    pdf_path?: string | null;
    xlsx_path?: string | null;
    supersedes_id: number | null;
    approved_at: string | null;
    filed_at: string | null;
    filed_reference: string | null;
    locked_at: string | null;
    created_at: string | null;
    updated_at: string | null;
    history: DeclarationStatusEvent[];
    payload: Form104Draft;
}

/**
 * Fila de la tabla de declaraciones previas (F5-09b).
 *
 * `editable` solo es verdadero para un borrador: una declaración aprobada o
 * presentada se consulta, pero no se modifica.
 */
export interface Form104DeclarationSummary {
    id: number;
    year: number;
    month: number;
    period_kind: PeriodKind;
    period_label: string;
    version: number;
    status: string;
    status_label: string;
    editable: boolean;
    tax_caused_cents: number | null;
    total_cents: number | null;
    checksum: string | null;
    pdf_path?: string | null;
    xlsx_path?: string | null;
    created_at: string | null;
    updated_at: string | null;
    approved_at: string | null;
    filed_at: string | null;
    filed_reference: string | null;
}

export interface Form104DeclarationFilters {
    search: string;
    year: number | null;
    periodKind: PeriodKind | 'all';
    status: string;
}

export interface Form104DeclarationMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

export type DeclarationExportFormat = 'pdf' | 'xlsx';

export type DeclarationExportStatus = 'queued' | 'processing' | 'completed' | 'failed';

/** Exportación asíncrona de una declaración (F5-08 / US-27). */
export interface DeclarationExport {
    id: string;
    declaration_id: number;
    type: string;
    format: DeclarationExportFormat;
    status: DeclarationExportStatus;
    filename: string | null;
    mime_type: string | null;
    size: number | null;
    checksum: string | null;
    error: string | null;
    expired: boolean;
    expires_at: string | null;
    download_url: string | null;
    created_at: string | null;
    updated_at: string | null;
    completed_at: string | null;
}

export interface DeclarationExportPollOptions {
    pollIntervalMs?: number;
    maxAttempts?: number;
}

const defaultExportPollOptions: Required<DeclarationExportPollOptions> = {
    pollIntervalMs: 1200,
    maxAttempts: 40,
};

export interface Form104IvaNatureReconciliation {
    confirmed_base_cents: number;
    confirmed_tax_cents: number;
    header_base_cents: number;
    header_tax_cents: number;
    diff_base_cents: number;
    diff_tax_cents: number;
}

export interface Form104IvaNature {
    items_total: number;
    confirmed: number;
    pending: number;
    complete: boolean;
    pending_base_cents: { sales: number; purchases: number };
    sales: Record<string, { base_cents: number; tax_cents: number }>;
    purchases: Record<string, { base_cents: number; tax_cents: number }>;
    reconciliation: {
        balanced: boolean | null;
        sales?: Form104IvaNatureReconciliation;
        purchases?: Form104IvaNatureReconciliation;
    };
}

export interface Form104Draft {
    company: {
        public_id: string;
        legal_name: string;
        ruc: string;
    };
    period: {
        form_code: string;
        resolution: string;
        year: number;
        month: number;
        /** Periodicidad con la que se declara el IVA (F5-09g). */
        period_kind: PeriodKind;
        period_label: string;
        period_number: number;
        from: string;
        to: string;
        /** Ruleset del formulario resuelto por la fecha del período (v4). */
        ruleset: string;
        ruleset_label: string;
        status: string | null;
        locked_at: string | null;
        computed_at: string | null;
        has_period: boolean;
        /** F5-07a: el último intento de agregación del período. */
        aggregation_status: 'pending' | 'completed' | 'failed';
        aggregation_error: string | null;
        aggregated_at: string | null;
    };
    status: {
        draft: boolean;
        editable: boolean;
        source: string;
        requires_signoff: boolean;
        /** Cuántos casilleros confirmó el contador en el período. */
        overrides_count: number;
        notice: string;
    };
    lines: Form104Line[];
    proportionality: {
        sales_zero: number;
        sales_general: number;
        proportionality_factor: string | null;
        proportionality_complement: string | null;
        purchases_common_tax_to_credit: number | null;
    };
    previous_periods: { year: number; month: number; status: string | null; complete: boolean }[];
    findings: { code: string; label: string; severity: string; total: number }[];
    /** Arrastre de la declaración cerrada anterior (F5-09f). */
    carry_forward?: {
        status: 'completed' | 'confirmed_zero' | 'pending';
        declaration_id: number | null;
        period_label: string | null;
        fields: Record<string, {
            status: 'completed' | 'confirmed_zero' | 'pending';
            declaration_id: number | null;
            period_label: string | null;
            source: { field: string; value_cents: number } | null;
            value_cents: number | null;
        }>;
    };
    /** Validaciones del SRI del período (F5-09f). */
    validation_findings?: {
        code: string;
        field: string;
        message: string;
        severity: string;
    }[];
    /** Clasificación de naturaleza IVA del período (F5-09c). */
    iva_nature?: Form104IvaNature;
    /** Cuestionario del paso 2 resuelto para el período (F5-09b). */
    profile: Form104Profile;
    official_form: {
        form_code: string;
        resolution: string;
        /** Acordeones del asistente, con sus bloques y casilleros. */
        groups: Form104OfficialGroup[];
        /** Distribución exacta del formulario del SRI, fila por fila. */
        layout: Form104LayoutGroup[];
        sections: Form104OfficialSection[];
    };
}

/** Diagnóstico de cobertura del 104 (F5-09h). */
export type Form104CoverageStatus = 'calculated' | 'provisional' | 'manual' | 'no_source' | 'not_applicable';

export interface Form104CoverageLine {
    field: string;
    label: string;
    section: string;
    group: string;
    block: string;
    status: Form104CoverageStatus;
    status_label: string;
    value_cents: number | null;
    requires_signoff: boolean;
    overridden: boolean;
    incomplete: boolean;
    missing: string[];
    note: string | null;
}

export interface Form104CoverageGap {
    code: string;
    label: string;
    count: number;
}

export interface Form104Coverage {
    source: 'draft' | 'declaration';
    company: { public_id: string };
    period: {
        year: number;
        month: number;
        period_kind: PeriodKind;
        period_label: string;
        from: string;
        to: string;
        ruleset: string;
        has_period: boolean;
        status: string | null;
        aggregation_status: string;
        aggregation_error: string | null;
    };
    declaration: {
        id: number;
        version: number;
        status: string;
        status_label: string;
        checksum: string | null;
    } | null;
    summary: {
        total_lines: number;
        calculated: number;
        provisional: number;
        manual: number;
        no_source: number;
        not_applicable: number;
        overridden: number;
        coverage_percent: number;
    };
    lines: Form104CoverageLine[];
    documents: {
        issued: number;
        issued_cancelled: number;
        received: number;
        received_cancelled: number;
        withholdings_received: number;
        items_total: number;
        items_iva_nature_confirmed: number;
        items_iva_nature_pending: number;
        items_classification_pending: number;
    };
    rates: {
        direction: string;
        document_type: string;
        sri_percentage_code: string;
        rate: string;
        iva_nature: string;
        payment_type: string;
        base_cents: number;
        tax_cents: number;
        retention_cents: number;
        documents_count: number;
    }[];
    reconciliation: {
        iva_nature: {
            balanced: boolean | null;
            sales?: Form104IvaNatureReconciliation;
            purchases?: Form104IvaNatureReconciliation;
        };
        pending_base_cents: { sales: number; purchases: number };
        validation_findings: { code: string; field: string; message: string; severity: string }[];
    };
    gaps: Form104CoverageGap[];
    closure: { ready: boolean; blockers: string[] };
    comparison: {
        has_differences: boolean;
        differences: {
            field: string;
            saved_value_cents: number | null;
            current_value_cents: number | null;
            saved_status: Form104CoverageStatus | null;
            current_status: Form104CoverageStatus | null;
        }[];
    } | null;
}

export const useForm104Store = defineStore('form_104', () => {
    const draft = ref<Form104Draft | null>(null);
    const declaration = ref<Form104Declaration | null>(null);
    const coverage = ref<Form104Coverage | null>(null);
    const declarationCoverage = ref<Form104Coverage | null>(null);
    const coverageLoading = ref(false);
    const coverageError = ref<string | null>(null);
    const loading = ref(false);
    const recomputing = ref(false);
    const saving = ref(false);
    const savingProfile = ref(false);
    const finalizing = ref(false);
    const savingOverride = ref<string | null>(null);
    const transitioningAction = ref<DeclarationTransition | null>(null);
    const transitioning = computed(() => transitioningAction.value !== null);
    const error = ref<string | null>(null);
    const saveError = ref<string | null>(null);
    const lifecycleError = ref<string | null>(null);
    const year = ref(new Date().getFullYear());
    const month = ref(new Date().getMonth() + 1);
    const periodKind = ref<PeriodKind>('monthly');

    const declarations = ref<Form104DeclarationSummary[]>([]);
    const declarationsLoading = ref(false);
    const declarationsError = ref<string | null>(null);
    const declarationsMeta = ref<Form104DeclarationMeta | null>(null);
    const exportingKey = ref<string | null>(null);
    const exportError = ref<string | null>(null);
    const declarationFilters = ref<Form104DeclarationFilters>({
        search: '',
        year: null,
        periodKind: 'all',
        status: 'all',
    });

    const lines = computed(() => draft.value?.lines ?? []);
    const sections = computed(() => draft.value?.official_form.sections ?? []);
    const groups = computed(() => draft.value?.official_form.groups ?? []);
    const layout = computed(() => draft.value?.official_form.layout ?? []);
    const profile = computed(() => draft.value?.profile ?? null);
    const periodOptions = computed(() => periodKindOptions(periodKind.value, year.value));
    const hasPeriod = computed(() => draft.value?.period.has_period ?? false);
    /** Solo un borrador se puede editar; una declaración cerrada es inmutable. */
    const declarationEditable = computed(() => declaration.value?.status === 'draft');
    const blockingFindings = computed(
        () => draft.value?.findings.reduce((total, finding) => total + finding.total, 0) ?? 0,
    );

    /** Campos con valor calculado (no manuales ni sin fuente). */
    const computedFields = computed(
        () => lines.value.filter((line) => !line.unavailable && !line.manual).length,
    );

    const pendingFields = computed(
        () => lines.value.filter((line) => line.unavailable || line.manual).length,
    );

    async function fetchDraft(companyId: string): Promise<void> {
        loading.value = true;
        error.value = null;

        try {
            const response = await getJson<{ data: Form104Draft }>(
                `/api/v1/companies/${companyId}/form-104?year=${year.value}&month=${month.value}`
                    + `&period_kind=${periodKind.value}`,
            );

            draft.value = response.data;
        } catch (caught: unknown) {
            draft.value = null;

            // Una sesión caducada no es un error del formulario: el router ya
            // lleva al login conservando la ruta actual.
            if (caught instanceof Error && 'status' in caught && (caught as { status?: number }).status === 401) {
                return;
            }

            error.value = caught instanceof Error ? caught.message : 'No se pudo cargar el borrador del 104.';
        } finally {
            loading.value = false;
        }
    }

    /**
     * F5-07d: recalcula los agregados del período desde la UI.
     *
     * El recálculo ya corre solo al cerrar cada sincronización del SRI; este
     * botón existe para un período que quedó vacío por un fallo anterior o con
     * datos corregidos a mano. Tras recalcular, vuelve a leer el borrador.
     */
    async function recompute(companyId: string): Promise<boolean> {
        recomputing.value = true;
        error.value = null;

        try {
            await postJson<unknown>(`/api/v1/companies/${companyId}/period-aggregates/recompute`, {
                year: year.value,
                month: month.value,
                period_kind: periodKind.value,
            });

            return true;
        } catch (caught: unknown) {
            error.value = caught instanceof Error ? caught.message : 'No se pudieron recalcular los agregados.';

            return false;
        } finally {
            recomputing.value = false;
        }
    }

    /**
     * Confirma el valor de un casillero del 104 (override del contador).
     *
     * El backend devuelve el borrador recalculado, así que la vista se
     * actualiza sin una segunda petición. El motivo es obligatorio.
     */
    async function saveOverride(
        companyId: string,
        lineCode: string,
        valueCents: number,
        reason: string,
    ): Promise<boolean> {
        savingOverride.value = lineCode;
        error.value = null;

        try {
            const response = await putJson<{ data: Form104Draft }>(
                `/api/v1/companies/${companyId}/form-104/overrides/${lineCode}`,
                {
                    year: year.value,
                    month: month.value,
                    period_kind: periodKind.value,
                    value_cents: valueCents,
                    reason,
                },
            );

            draft.value = response.data;

            return true;
        } catch (caught: unknown) {
            error.value = caught instanceof Error
                ? caught.message
                : 'No se pudo confirmar el casillero.';

            return false;
        } finally {
            savingOverride.value = null;
        }
    }

    /** Retira la confirmación manual y vuelve al cálculo automático. */
    async function deleteOverride(companyId: string, lineCode: string): Promise<boolean> {
        savingOverride.value = lineCode;
        error.value = null;

        try {
            const response = await deleteJson<{ data: Form104Draft }>(
                `/api/v1/companies/${companyId}/form-104/overrides/${lineCode}`
                    + `?year=${year.value}&month=${month.value}&period_kind=${periodKind.value}`,
            );

            draft.value = response.data;

            return true;
        } catch (caught: unknown) {
            error.value = caught instanceof Error
                ? caught.message
                : 'No se pudo retirar la confirmación del casillero.';

            return false;
        } finally {
            savingOverride.value = null;
        }
    }

    /**
     * F5-02/F5-05: genera y guarda el borrador del 104 como declaración.
     *
     * El backend rechaza (422) un período sin agregados completos. Si la
     * última versión ya está en revisión, aprobada o presentada, `reason` es
     * obligatorio y se crea la versión siguiente.
     */
    async function saveDraft(companyId: string, reason?: string): Promise<boolean> {
        saving.value = true;
        saveError.value = null;

        try {
            const response = await postJson<{ data: Form104Declaration }>(
                `/api/v1/companies/${companyId}/form-104`,
                {
                    year: year.value,
                    month: month.value,
                    period_kind: periodKind.value,
                    ...(reason !== undefined && reason.trim() !== '' ? { reason } : {}),
                },
            );

            declaration.value = response.data;

            return true;
        } catch (caught: unknown) {
            saveError.value = caught instanceof Error ? caught.message : 'No se pudo guardar el borrador del 104.';

            return false;
        } finally {
            saving.value = false;
        }
    }

    /**
     * F5-09b: guarda el cuestionario del paso 2 del asistente.
     *
     * El backend recalcula el borrador con la visibilidad del perfil, así que
     * la respuesta sustituye el draft sin una segunda petición.
     */
    async function saveProfile(
        companyId: string,
        answers: Record<string, boolean>,
    ): Promise<boolean> {
        savingProfile.value = true;
        lifecycleError.value = null;

        try {
            const response = await putJson<{ data: Form104Draft }>(
                `/api/v1/companies/${companyId}/form-104/profile`,
                {
                    year: year.value,
                    month: month.value,
                    period_kind: periodKind.value,
                    answers,
                },
            );

            draft.value = response.data;

            return true;
        } catch (caught: unknown) {
            lifecycleError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo guardar el cuestionario del 104.';

            return false;
        } finally {
            savingProfile.value = false;
        }
    }

    /**
     * F5-09g: guarda el 104 como declaración definitiva.
     *
     * Encadena revisión y aprobación en el backend y deja la declaración
     * bloqueada; el perfil del período queda bloqueado con ella.
     */
    async function finalizeDeclaration(companyId: string, reason?: string): Promise<boolean> {
        finalizing.value = true;
        saveError.value = null;

        try {
            const response = await postJson<{ data: Form104Declaration }>(
                `/api/v1/companies/${companyId}/form-104/finalize`,
                {
                    year: year.value,
                    month: month.value,
                    period_kind: periodKind.value,
                    ...(reason !== undefined && reason.trim() !== '' ? { reason } : {}),
                },
            );

            declaration.value = response.data;

            return true;
        } catch (caught: unknown) {
            saveError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo guardar la declaración definitiva del 104.';

            return false;
        } finally {
            finalizing.value = false;
        }
    }

    /**
     * F5-05: mueve la declaración por su ciclo de vida.
     *
     * `file` exige la referencia de la presentación; `request-changes` exige
     * motivo. El error queda en `lifecycleError` para la página.
     */
    async function transitionDeclaration(
        companyId: string,
        declarationId: number,
        action: DeclarationTransition,
        body: { reason?: string; filed_reference?: string } = {},
    ): Promise<boolean> {
        transitioningAction.value = action;
        lifecycleError.value = null;

        try {
            const response = await postJson<{ data: Form104Declaration }>(
                `/api/v1/companies/${companyId}/form-104/${declarationId}/${action}`,
                {
                    ...(body.reason !== undefined && body.reason.trim() !== '' ? { reason: body.reason } : {}),
                    ...(body.filed_reference !== undefined && body.filed_reference.trim() !== ''
                        ? { filed_reference: body.filed_reference }
                        : {}),
                },
            );

            declaration.value = response.data;

            return true;
        } catch (caught: unknown) {
            lifecycleError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo cambiar el estado de la declaración.';

            return false;
        } finally {
            transitioningAction.value = null;
        }
    }

    /**
     * F5-09h: lee el diagnóstico agregado de cobertura del borrador o de una
     * declaración persistida concreta.
     */
    async function fetchCoverage(companyId: string, declarationId?: number): Promise<void> {
        coverageLoading.value = true;
        coverageError.value = null;

        try {
            const url = declarationId === undefined
                ? `/api/v1/companies/${companyId}/form-104/coverage?year=${year.value}&month=${month.value}&period_kind=${periodKind.value}`
                : `/api/v1/companies/${companyId}/form-104/declarations/${declarationId}/coverage`;

            const response = await getJson<{ data: Form104Coverage }>(url);

            if (declarationId === undefined) {
                coverage.value = response.data;
            } else {
                declarationCoverage.value = response.data;
            }
        } catch (caught: unknown) {
            coverageError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo cargar el diagnóstico de cobertura del 104.';
        } finally {
            coverageLoading.value = false;
        }
    }

    /** F5-02: lee la última declaración persistida del período. */
    async function fetchDeclaration(companyId: string): Promise<void> {
        try {
            const response = await getJson<{ data: Form104Declaration | null }>(
                `/api/v1/companies/${companyId}/form-104/declaration?year=${year.value}&month=${month.value}`
                    + `&period_kind=${periodKind.value}`,
            );

            declaration.value = response.data;
        } catch {
            // La declaración guardada es informativa: un fallo no impide ver el
            // borrador recalculado.
            declaration.value = null;
        }
    }

    function setPeriod(nextYear: number, nextMonth: number, nextKind?: PeriodKind): void {
        year.value = nextYear;
        periodKind.value = nextKind ?? periodKind.value;
        // El mes siempre pertenece a una opción válida de la periodicidad
        // vigente: semestral solo enero/julio y anual solo enero. Sin esto el
        // selector del asistente muestra el número crudo (p. ej. «12») cuando
        // un período dejó el mes fuera de las opciones.
        month.value = startMonthForKind(periodKind.value, nextMonth);
    }

    /**
     * F5-09b: lista las declaraciones previas con sus filtros.
     *
     * La tabla de entrada del 104 usa esta petición; el histórico se pagina en
     * el backend para no traer todos los períodos del contribuyente.
     */
    async function fetchDeclarations(companyId: string, page = 1): Promise<void> {
        declarationsLoading.value = true;
        declarationsError.value = null;

        const filters = declarationFilters.value;
        const params = new URLSearchParams();

        params.set('page', String(page));
        params.set('per_page', '15');

        if (filters.search.trim() !== '') {
            params.set('search', filters.search.trim());
        }

        if (filters.year !== null) {
            params.set('year', String(filters.year));
        }

        if (filters.periodKind !== 'all') {
            params.set('period_kind', filters.periodKind);
        }

        if (filters.status !== 'all') {
            params.set('status', filters.status);
        }

        try {
            const response = await getJson<{
                data: Form104DeclarationSummary[];
                meta: Form104DeclarationMeta;
            }>(`/api/v1/companies/${companyId}/form-104/declarations?${params.toString()}`);

            declarations.value = response.data;
            declarationsMeta.value = response.meta ?? null;
        } catch (caught: unknown) {
            declarations.value = [];
            declarationsMeta.value = null;
            declarationsError.value = caught instanceof Error
                ? caught.message
                : 'No se pudieron cargar las declaraciones del 104.';
        } finally {
            declarationsLoading.value = false;
        }
    }

    function exportKey(declarationId: number, format: DeclarationExportFormat): string {
        return `${declarationId}:${format}`;
    }

    function isTerminalExport(status: DeclarationExportStatus): boolean {
        return status === 'completed' || status === 'failed';
    }

    function wait(ms: number): Promise<void> {
        return new Promise((resolve) => {
            setTimeout(resolve, ms);
        });
    }

    /**
     * F5-08: encola el PDF/Excel de una declaración y espera el artefacto.
     *
     * El backend devuelve 202 con la exportación en cola; el store consulta el
     * estado hasta que queda `completed` o `failed`. La descarga se hace con la
     * URL firmada que devuelve el endpoint de estado (expira en minutos).
     */
    async function requestDeclarationExport(
        companyId: string,
        declarationId: number,
        format: DeclarationExportFormat,
        options: DeclarationExportPollOptions = {},
    ): Promise<DeclarationExport | null> {
        exportingKey.value = exportKey(declarationId, format);
        exportError.value = null;

        const poll = { ...defaultExportPollOptions, ...options };

        try {
            const created = await postJson<{ data: DeclarationExport }>(
                `/api/v1/companies/${companyId}/declarations/${declarationId}/exports`,
                { format },
            );

            let current = created.data;

            for (let attempt = 0; attempt < poll.maxAttempts && !isTerminalExport(current.status); attempt++) {
                await wait(poll.pollIntervalMs);

                const response = await getJson<{ data: DeclarationExport }>(
                    `/api/v1/companies/${companyId}/declarations/${declarationId}/exports/${current.id}`,
                );

                current = response.data;
            }

            if (current.status === 'failed') {
                exportError.value = current.error ?? 'No se pudo generar la exportación.';

                return current;
            }

            if (!isTerminalExport(current.status)) {
                exportError.value = 'La exportación está tardando más de lo esperado. Intenta de nuevo en unos minutos.';

                return current;
            }

            if (current.expired || current.download_url === null) {
                exportError.value = 'La exportación expiró. Solicita una nueva descarga.';

                return current;
            }

            return current;
        } catch (caught: unknown) {
            exportError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo solicitar la exportación de la declaración.';

            return null;
        } finally {
            exportingKey.value = null;
        }
    }

    function clearExportError(): void {
        exportError.value = null;
    }

    /** Lee una declaración concreta con la foto del formulario que se guardó. */
    async function fetchDeclarationById(
        companyId: string,
        declarationId: number,
    ): Promise<Form104Declaration | null> {
        declarationsError.value = null;

        try {
            const response = await getJson<{ data: Form104Declaration }>(
                `/api/v1/companies/${companyId}/form-104/declarations/${declarationId}`,
            );

            declaration.value = response.data;

            return response.data;
        } catch (caught: unknown) {
            declarationsError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo cargar la declaración del 104.';

            return null;
        }
    }

    /**
     * Carga una declaración guardada en el asistente.
     *
     * El borrador pasa a ser la foto persistida, no el recálculo actual: al
     * consultar una declaración cerrada se muestra exactamente lo presentado.
     */
    function hydrateDeclaration(saved: Form104Declaration): void {
        declaration.value = saved;
        draft.value = saved.payload;
        setPeriod(saved.year, saved.month, saved.period_kind);
    }

    function resetDeclarationFilters(): void {
        declarationFilters.value = {
            search: '',
            year: null,
            periodKind: 'all',
            status: 'all',
        };
    }

    function reset(): void {
        draft.value = null;
        declaration.value = null;
        coverage.value = null;
        declarationCoverage.value = null;
        coverageError.value = null;
        coverageLoading.value = false;
        declarations.value = [];
        declarationsMeta.value = null;
        declarationsError.value = null;
        exportingKey.value = null;
        exportError.value = null;
        error.value = null;
        saveError.value = null;
        lifecycleError.value = null;
        loading.value = false;
        declarationsLoading.value = false;
        recomputing.value = false;
        saving.value = false;
        savingProfile.value = false;
        finalizing.value = false;
        savingOverride.value = null;
        transitioningAction.value = null;
    }

    return {
        draft,
        declaration,
        coverage,
        declarationCoverage,
        coverageLoading,
        coverageError,
        loading,
        recomputing,
        saving,
        savingProfile,
        finalizing,
        savingOverride,
        transitioning,
        transitioningAction,
        error,
        saveError,
        lifecycleError,
        year,
        month,
        periodKind,
        declarations,
        declarationsLoading,
        declarationsError,
        declarationsMeta,
        exportingKey,
        exportError,
        declarationFilters,
        lines,
        sections,
        groups,
        layout,
        profile,
        periodOptions,
        hasPeriod,
        declarationEditable,
        blockingFindings,
        computedFields,
        pendingFields,
        fetchDraft,
        fetchCoverage,
        fetchDeclaration,
        fetchDeclarations,
        fetchDeclarationById,
        requestDeclarationExport,
        clearExportError,
        hydrateDeclaration,
        resetDeclarationFilters,
        recompute,
        saveDraft,
        saveProfile,
        finalizeDeclaration,
        saveOverride,
        deleteOverride,
        transitionDeclaration,
        setPeriod,
        reset,
    };
});
