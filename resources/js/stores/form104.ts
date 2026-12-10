import { computed, ref } from 'vue';

import { defineStore } from 'pinia';

import { getJson, postJson, putJson, deleteJson } from '@/lib/api';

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
    manual: boolean;
    /** Cifra confirmada por el contador; reemplaza el cálculo automático. */
    overridden: boolean;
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
    version: number;
    status: string;
    status_label: string;
    checksum: string | null;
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
    official_form: {
        form_code: string;
        resolution: string;
        sections: Form104OfficialSection[];
    };
}

export const useForm104Store = defineStore('form_104', () => {
    const draft = ref<Form104Draft | null>(null);
    const declaration = ref<Form104Declaration | null>(null);
    const loading = ref(false);
    const recomputing = ref(false);
    const saving = ref(false);
    const savingOverride = ref<string | null>(null);
    const transitioningAction = ref<DeclarationTransition | null>(null);
    const transitioning = computed(() => transitioningAction.value !== null);
    const error = ref<string | null>(null);
    const saveError = ref<string | null>(null);
    const lifecycleError = ref<string | null>(null);
    const year = ref(new Date().getFullYear());
    const month = ref(new Date().getMonth() + 1);

    const lines = computed(() => draft.value?.lines ?? []);
    const sections = computed(() => draft.value?.official_form.sections ?? []);
    const hasPeriod = computed(() => draft.value?.period.has_period ?? false);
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
                `/api/v1/companies/${companyId}/form-104?year=${year.value}&month=${month.value}`,
            );

            draft.value = response.data;
        } catch (caught: unknown) {
            draft.value = null;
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
                    + `?year=${year.value}&month=${month.value}`,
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

    /** F5-02: lee la última declaración persistida del período. */
    async function fetchDeclaration(companyId: string): Promise<void> {
        try {
            const response = await getJson<{ data: Form104Declaration | null }>(
                `/api/v1/companies/${companyId}/form-104/declaration?year=${year.value}&month=${month.value}`,
            );

            declaration.value = response.data;
        } catch {
            // La declaración guardada es informativa: un fallo no impide ver el
            // borrador recalculado.
            declaration.value = null;
        }
    }

    function setPeriod(nextYear: number, nextMonth: number): void {
        year.value = nextYear;
        month.value = nextMonth;
    }

    function reset(): void {
        draft.value = null;
        declaration.value = null;
        error.value = null;
        saveError.value = null;
        lifecycleError.value = null;
        loading.value = false;
        recomputing.value = false;
        saving.value = false;
        savingOverride.value = null;
        transitioningAction.value = null;
    }

    return {
        draft,
        declaration,
        loading,
        recomputing,
        saving,
        savingOverride,
        transitioning,
        transitioningAction,
        error,
        saveError,
        lifecycleError,
        year,
        month,
        lines,
        sections,
        hasPeriod,
        blockingFindings,
        computedFields,
        pendingFields,
        fetchDraft,
        fetchDeclaration,
        recompute,
        saveDraft,
        saveOverride,
        deleteOverride,
        transitionDeclaration,
        setPeriod,
        reset,
    };
});
