import { computed, ref } from 'vue';

import { defineStore } from 'pinia';

import { getJson, postJson } from '@/lib/api';

export interface Form103Line {
    tax_type: string;
    retention_code: string;
    base_cents: number;
    retained_cents: number;
    documents_count: number;
}

export interface Form103Draft {
    company: { public_id: string; legal_name: string; ruc: string };
    period: {
        form_code: string;
        year: number;
        month: number;
        from: string;
        to: string;
        has_period: boolean;
        aggregation_status: string;
        aggregation_error: string | null;
        unclassified_retention_lines: number;
    };
    status: { draft: boolean; editable: boolean; source: string; requires_signoff: boolean; notice: string };
    lines: Form103Line[];
}

export interface Form103Declaration {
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
    history: { from_status: string | null; to_status: string; reason: string | null; user_name: string | null; created_at: string | null }[];
    payload: Form103Draft;
}

export type Form103Transition = 'submit' | 'request-changes' | 'approve' | 'file';

export const useForm103Store = defineStore('form103', () => {
    const draft = ref<Form103Draft | null>(null);
    const declaration = ref<Form103Declaration | null>(null);
    const loading = ref(false);
    const saving = ref(false);
    const transitioning = ref(false);
    const transitioningAction = ref<Form103Transition | null>(null);
    const error = ref<string | null>(null);
    const saveError = ref<string | null>(null);
    const lifecycleError = ref<string | null>(null);
    const year = ref<number>(new Date().getFullYear());
    const month = ref<number>(new Date().getMonth() + 1);

    const lines = computed(() => draft.value?.lines ?? []);

    async function fetchDraft(companyId: string): Promise<void> {
        loading.value = true;
        error.value = null;

        try {
            const response = await getJson<{ data: Form103Draft }>(
                `/api/v1/companies/${companyId}/form-103?year=${year.value}&month=${month.value}`,
            );

            draft.value = response.data;
        } catch (caught: unknown) {
            error.value = caught instanceof Error ? caught.message : 'No se pudo cargar el formulario 103.';
            draft.value = null;
        } finally {
            loading.value = false;
        }
    }

    async function fetchDeclaration(companyId: string): Promise<void> {
        try {
            const response = await getJson<{ data: Form103Declaration | null }>(
                `/api/v1/companies/${companyId}/form-103/declaration?year=${year.value}&month=${month.value}`,
            );

            declaration.value = response.data;
        } catch (caught: unknown) {
            if (caught instanceof Error) {
                // keep
            }

            declaration.value = null;
        }
    }

    async function saveDraft(companyId: string, reason?: string): Promise<boolean> {
        saving.value = true;
        saveError.value = null;

        try {
            const response = await postJson<{ data: Form103Declaration }>(
                `/api/v1/companies/${companyId}/form-103`,
                {
                    year: year.value,
                    month: month.value,
                    ...(reason !== undefined && reason.trim() !== '' ? { reason } : {}),
                },
            );

            declaration.value = response.data;

            return true;
        } catch (caught: unknown) {
            saveError.value = caught instanceof Error ? caught.message : 'No se pudo guardar el borrador del 103.';

            return false;
        } finally {
            saving.value = false;
        }
    }

    async function transitionDeclaration(
        companyId: string,
        declarationId: number,
        action: Form103Transition,
        body: { reason?: string; filed_reference?: string } = {},
    ): Promise<boolean> {
        transitioningAction.value = action;
        transitioning.value = true;
        lifecycleError.value = null;

        try {
            const response = await postJson<{ data: Form103Declaration }>(
                `/api/v1/companies/${companyId}/form-103/${declarationId}/${action}`,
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
            transitioning.value = false;
        }
    }

    function setPeriod(y: number, m: number): void {
        year.value = y;
        month.value = m;
    }

    function reset(): void {
        draft.value = null;
        declaration.value = null;
        error.value = null;
        saveError.value = null;
        lifecycleError.value = null;
        loading.value = false;
        saving.value = false;
        transitioning.value = false;
        transitioningAction.value = null;
    }

    return {
        draft,
        declaration,
        loading,
        saving,
        transitioning,
        transitioningAction,
        error,
        saveError,
        lifecycleError,
        year,
        month,
        lines,
        fetchDraft,
        fetchDeclaration,
        saveDraft,
        transitionDeclaration,
        setPeriod,
        reset,
    };
});
