import { ref } from 'vue';

import { defineStore } from 'pinia';

import type { IvaDirection } from '@/lib/ivaNature';
import { deleteJson, getJson, postJson } from '@/lib/api';

export type IvaNatureMatchType = 'main_code' | 'description';

/** Regla explícita de naturaleza IVA definida por el contador (F5-09c). */
export interface IvaNatureRuleApi {
    id: number;
    direction: IvaDirection;
    match_type: IvaNatureMatchType;
    match_type_label: string;
    pattern: string;
    iva_nature: string;
    iva_nature_label: string;
    is_active: boolean;
    created_by: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface SaveIvaNatureRulePayload {
    direction: IvaDirection;
    match_type: IvaNatureMatchType;
    pattern: string;
    iva_nature: string;
    apply_pending?: boolean;
}

export interface SaveIvaNatureRuleResponse {
    data: IvaNatureRuleApi;
    meta?: {
        created?: boolean;
        applied?: number;
        skipped_locked?: number;
    };
}

export interface ApplyIvaNatureRuleResult {
    applied: number;
    documents: number;
    skipped_locked: number;
}

export const useIvaNatureRulesStore = defineStore('iva_nature_rules', () => {
    const rules = ref<IvaNatureRuleApi[]>([]);
    const loading = ref(false);
    const error = ref<string | null>(null);

    async function fetchRules(direction: string = 'all'): Promise<void> {
        loading.value = true;
        error.value = null;

        try {
            const query = direction === 'all' ? '' : `?direction=${encodeURIComponent(direction)}`;
            const response = await getJson<{ data: IvaNatureRuleApi[] }>(`/api/v1/iva-nature-rules${query}`);
            rules.value = response.data ?? [];
        } catch (caught: unknown) {
            error.value = caught instanceof Error ? caught.message : 'No se pudieron cargar las reglas de naturaleza IVA.';
        } finally {
            loading.value = false;
        }
    }

    async function saveRule(payload: SaveIvaNatureRulePayload): Promise<SaveIvaNatureRuleResponse> {
        return postJson<SaveIvaNatureRuleResponse>('/api/v1/iva-nature-rules', payload);
    }

    async function applyRule(id: number): Promise<ApplyIvaNatureRuleResult> {
        const response = await postJson<{ data: ApplyIvaNatureRuleResult }>(`/api/v1/iva-nature-rules/${id}/apply`, {});

        return response.data;
    }

    async function deleteRule(id: number): Promise<void> {
        await deleteJson(`/api/v1/iva-nature-rules/${id}`);
    }

    return {
        rules,
        loading,
        error,
        fetchRules,
        saveRule,
        applyRule,
        deleteRule,
    };
});
