import { computed, ref } from 'vue';

import { defineStore } from 'pinia';

import { deleteJson, getJson, postJson } from '@/lib/api';

export interface RetentionRateOption {
    id: number;
    rate: string | null;
    condition_key: string | null;
    condition_label: string | null;
    legal_basis: string | null;
    display_order: number;
}

export interface RetentionRateRow {
    id: number;
    code: string;
    form_103_field: string | null;
    rate: string | null;
    rate_kind: string;
    rate_kind_label: string;
    rate_expression: string | null;
    changed_in_publication: boolean;
    label: string;
    legal_basis: string | null;
    valid_from: string;
    valid_to: string | null;
    options: RetentionRateOption[];
}

export interface RetentionTable {
    id: number;
    tax_type: string;
    tax_type_label: string;
    name: string;
    effective_from: string;
    effective_to: string | null;
    status: string;
    status_label: string;
    revision: number;
    published_at: string | null;
    source_file_name: string | null;
    source_checksum: string | null;
    row_count: number;
    imported_by: number | null;
    imported_at: string | null;
    activated_by: number | null;
    activated_at: string | null;
    notes: string | null;
    rates: RetentionRateRow[];
    created_at: string | null;
    updated_at: string | null;
}

export interface RetentionPreview {
    tax_type: string;
    effective_from: string;
    sheet: string;
    sheets: string[];
    notes: string;
    row_count: number;
    rows: Array<{
        code: string;
        label: string;
        form_103_field: string | null;
        rate: string | null;
        kind: string;
        rate_expression: string | null;
        changed: boolean;
        options: Array<{ rate: string | null; condition_key: string | null; condition_label: string | null }>;
    }>;
    diff: {
        added: string[];
        changed: Array<{ code: string; label: string; from: Record<string, unknown>; to: Record<string, unknown> }>;
        removed: string[];
        unchanged: number;
    };
    baseline_table_id: number | null;
    source_file_name: string;
    source_checksum: string;
}

export const usePercentageTableStore = defineStore('percentageTables', () => {
    const tables = ref<RetentionTable[]>([]);
    const selected = ref<RetentionTable | null>(null);
    const loading = ref(false);
    const error = ref<string | null>(null);

    const activeTables = computed(() => tables.value.filter((t) => t.status === 'active'));

    async function fetchAll(taxType?: string): Promise<void> {
        loading.value = true;
        error.value = null;

        try {
            const qs = taxType ? `?tax_type=${encodeURIComponent(taxType)}` : '';
            const response = await getJson<{ data: RetentionTable[] }>(`/api/v1/retention-tables${qs}`);
            tables.value = response.data;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'No se pudieron cargar las tablas.';
        } finally {
            loading.value = false;
        }
    }

    async function fetchOne(id: number): Promise<RetentionTable> {
        const response = await getJson<{ data: RetentionTable }>(`/api/v1/retention-tables/${id}`);
        selected.value = response.data;

        return response.data;
    }

    async function preview(file: File, taxType: string, effectiveFrom?: string, baselineTableId?: number, sheet?: string): Promise<RetentionPreview> {
        const form = new FormData();
        form.append('file', file);
        form.append('tax_type', taxType);

        if (effectiveFrom) {
            form.append('effective_from', effectiveFrom);
        }

        if (baselineTableId) {
            form.append('baseline_table_id', String(baselineTableId));
        }

        if (sheet) {
            form.append('sheet', sheet);
        }

        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const response = await fetch('/api/v1/retention-tables/preview', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token,
            },
            body: form,
        });

        if (!response.ok) {
            const text = await response.text();
            let message = `La API respondió con estado ${response.status}.`;

            try {
                const data = JSON.parse(text) as { detail?: string; message?: string };

                message = data.detail ?? data.message ?? message;
            } catch {
                // noop
            }

            throw new Error(message);
        }

        const json = (await response.json()) as { data: RetentionPreview };

        return json.data;
    }

    async function store(payload: {
        tax_type: string;
        effective_from: string;
        name: string;
        rows: RetentionPreview['rows'];
        source_file_name?: string;
        source_checksum?: string;
        notes?: string;
    }): Promise<RetentionTable> {
        const response = await postJson<{ data: RetentionTable }>('/api/v1/retention-tables', payload);

        tables.value.unshift(response.data);

        return response.data;
    }

    async function copy(sourceTableId: number, effectiveFrom: string, name?: string): Promise<RetentionTable> {
        const response = await postJson<{ data: RetentionTable }>('/api/v1/retention-tables/copy', {
            source_table_id: sourceTableId,
            effective_from: effectiveFrom,
            name,
        });

        tables.value.unshift(response.data);

        return response.data;
    }

    async function activate(id: number): Promise<RetentionTable> {
        const response = await postJson<{ data: RetentionTable }>(`/api/v1/retention-tables/${id}/activate`, {});

        const index = tables.value.findIndex((t) => t.id === id);

        if (index !== -1) {
            tables.value[index] = response.data;
        }

        await fetchAll();

        return response.data;
    }

    async function destroy(id: number): Promise<void> {
        await deleteJson(`/api/v1/retention-tables/${id}`);
        tables.value = tables.value.filter((t) => t.id !== id);
    }

    async function updateSource(id: number, file: File, effectiveFrom?: string): Promise<RetentionTable> {
        const form = new FormData();
        form.append('file', file);

        if (effectiveFrom) {
            form.append('effective_from', effectiveFrom);
        }

        const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
        const response = await fetch(`/api/v1/retention-tables/${id}/source`, {
            method: 'PUT',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token,
            },
            body: form,
        });

        if (!response.ok) {
            const text = await response.text();
            let message = `La API respondió con estado ${response.status}.`;

            try {
                const data = JSON.parse(text) as { detail?: string; message?: string };

                message = data.detail ?? data.message ?? message;
            } catch {
                // noop
            }

            throw new Error(message);
        }

        const json = (await response.json()) as { data: RetentionTable };
        const index = tables.value.findIndex((t) => t.id === id);

        if (index !== -1) {
            tables.value[index] = json.data;
        }

        return json.data;
    }

    return {
        tables,
        selected,
        loading,
        error,
        activeTables,
        fetchAll,
        fetchOne,
        preview,
        store,
        copy,
        activate,
        destroy,
        updateSource,
    };
});
