<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';

import { useToast } from '@nuxt/ui/composables/useToast';
import AppPage from '@/components/layout/AppPage.vue';
import AppShell from '@/layouts/AppShell.vue';
import type { RetentionPreview, RetentionTable } from '@/stores/retentionTables';
import { useRetentionTableStore } from '@/stores/retentionTables';

const store = useRetentionTableStore();
const toast = useToast();

const taxTypeFilter = ref<string>('IR');
const preview = ref<RetentionPreview | null>(null);
const previewFile = ref<File | null>(null);
const uploadOpen = ref(false);
const copyOpen = ref(false);
const detailOpen = ref(false);
const selectedTable = ref<RetentionTable | null>(null);

const uploadForm = reactive({
    taxType: 'IR',
    effectiveFrom: '',
    baselineTableId: null as number | null,
    name: '',
    notes: '',
});

const copyForm = reactive({
    sourceTableId: null as number | null,
    effectiveFrom: '',
    name: '',
});

const committing = ref(false);
const previewing = ref(false);

const filteredTables = computed(() => {
    if (!taxTypeFilter.value) {
        return store.tables;
    }

    return store.tables.filter((t) => t.tax_type === taxTypeFilter.value);
});

onMounted(async () => {
    await store.fetchAll();
});

function statusColor(status: string): string {
    return {
        draft: 'warning',
        active: 'success',
        superseded: 'neutral',
    }[status] ?? 'neutral';
}

async function handlePreview(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];

    if (!file) {
        return;
    }

    previewFile.value = file;
    previewing.value = true;

    try {
        preview.value = await store.preview(file, uploadForm.taxType, uploadForm.effectiveFrom || undefined, uploadForm.baselineTableId ?? undefined);

        if (!uploadForm.effectiveFrom && preview.value.effective_from) {
            uploadForm.effectiveFrom = preview.value.effective_from;
        }

        if (!uploadForm.name) {
            uploadForm.name = `Retenciones ${uploadForm.taxType} — ${preview.value.effective_from}`;
        }
    } catch (err) {
        toast.add({ title: 'Error al leer el archivo', description: err instanceof Error ? err.message : 'Error desconocido', color: 'error' });
    } finally {
        previewing.value = false;
    }
}

async function handleCommit(): Promise<void> {
    if (!preview.value) {
        return;
    }

    committing.value = true;

    try {
        const table = await store.store({
            tax_type: uploadForm.taxType,
            effective_from: uploadForm.effectiveFrom || preview.value.effective_from,
            name: uploadForm.name || `Retenciones ${uploadForm.taxType}`,
            rows: preview.value.rows.map((row) => ({
                code: row.code,
                label: row.label,
                form_103_field: row.form_103_field,
                rate: row.rate,
                kind: row.kind,
                rate_expression: row.rate_expression,
                changed: row.changed,
                options: row.options,
            })),
            source_file_name: preview.value.source_file_name,
            source_checksum: preview.value.source_checksum,
            notes: uploadForm.notes || undefined,
        });

        toast.add({ title: 'Tabla creada en borrador', description: table.name, color: 'success' });
        uploadOpen.value = false;
        preview.value = null;
        previewFile.value = null;
    } catch (err) {
        toast.add({ title: 'No se pudo crear la tabla', description: err instanceof Error ? err.message : 'Error desconocido', color: 'error' });
    } finally {
        committing.value = false;
    }
}

async function handleCopy(): Promise<void> {
    if (!copyForm.sourceTableId || !copyForm.effectiveFrom) {
        return;
    }

    try {
        const table = await store.copy(copyForm.sourceTableId, copyForm.effectiveFrom, copyForm.name || undefined);
        toast.add({ title: 'Tabla copiada en borrador', description: table.name, color: 'success' });
        copyOpen.value = false;
    } catch (err) {
        toast.add({ title: 'No se pudo copiar', description: err instanceof Error ? err.message : 'Error desconocido', color: 'error' });
    }
}

async function handleActivate(table: RetentionTable): Promise<void> {
    try {
        await store.activate(table.id);
        toast.add({ title: 'Tabla activada', description: table.name, color: 'success' });
    } catch (err) {
        toast.add({ title: 'No se pudo activar', description: err instanceof Error ? err.message : 'Error desconocido', color: 'error' });
    }
}

async function handleDelete(table: RetentionTable): Promise<void> {
    if (!confirm(`¿Eliminar la tabla «${table.name}»?`)) {
        return;
    }

    try {
        await store.destroy(table.id);
        toast.add({ title: 'Tabla eliminada', color: 'success' });
    } catch (err) {
        toast.add({ title: 'No se pudo eliminar', description: err instanceof Error ? err.message : 'Error desconocido', color: 'error' });
    }
}

async function openDetail(table: RetentionTable): Promise<void> {
    selectedTable.value = await store.fetchOne(table.id);
    detailOpen.value = true;
}

const canManage = computed(() => {
    const role = (window as any).__role ?? 'owner';

    return true;
});
</script>

<template>
    <AppShell>
        <AppPage title="Tablas de porcentajes de retención" description="Cargue, copie y active las tablas de retención por mes y año.">
            <div class="mb-4 flex flex-wrap items-center gap-3">
                <USelect
                    v-model="taxTypeFilter"
                    :options="[
                        { label: 'Impuesto a la Renta', value: 'IR' },
                        { label: 'IVA', value: 'IVA' },
                    ]"
                    class="w-56"
                />
                <UButton color="primary" icon="i-lucide-upload" @click="uploadOpen = true">
                    Cargar Excel
                </UButton>
                <UButton color="neutral" variant="soft" icon="i-lucide-copy" @click="copyOpen = true">
                    Copiar tabla
                </UButton>
            </div>

            <UTable :rows="filteredTables" :columns="[
                { key: 'name', label: 'Tabla' },
                { key: 'effective_from', label: 'Vigencia desde' },
                { key: 'effective_to', label: 'Vigencia hasta' },
                { key: 'status', label: 'Estado' },
                { key: 'row_count', label: 'Filas' },
                { key: 'actions', label: '' },
            ]">
                <template #status-data="{ row }">
                    <UBadge :color="statusColor(row.status)">{{ row.status_label }}</UBadge>
                </template>
                <template #actions-data="{ row }">
                    <div class="flex gap-2">
                        <UButton size="xs" variant="ghost" @click="openDetail(row)">Ver</UButton>
                        <UButton v-if="row.status === 'draft'" size="xs" color="success" variant="soft" @click="handleActivate(row)">Activar</UButton>
                        <UButton size="xs" color="error" variant="ghost" @click="handleDelete(row)">Eliminar</UButton>
                    </div>
                </template>
            </UTable>

            <UModal v-model:open="uploadOpen" title="Cargar tabla desde Excel">
                <template #body>
                    <div class="space-y-4">
                        <USelect v-model="uploadForm.taxType" :options="[{ label: 'IR', value: 'IR' }, { label: 'IVA', value: 'IVA' }]" label="Tipo de impuesto" />
                        <UInput v-model="uploadForm.effectiveFrom" type="date" label="Vigencia desde (día 1)" />
                        <UInput v-model="uploadForm.name" label="Nombre" />
                        <UTextarea v-model="uploadForm.notes" label="Notas" />
                        <input type="file" accept=".xls,.xlsx" @change="handlePreview" />
                        <div v-if="previewing" class="text-sm text-muted">Leyendo archivo…</div>
                        <div v-if="preview" class="space-y-2 text-sm">
                            <p><strong>{{ preview.row_count }}</strong> filas leídas de la hoja «{{ preview.sheet }}».</p>
                            <p>Añadidas: {{ preview.diff.added.length }} · Modificadas: {{ preview.diff.changed.length }} · Eliminadas: {{ preview.diff.removed.length }} · Sin cambios: {{ preview.diff.unchanged }}.</p>
                        </div>
                    </div>
                </template>
                <template #footer>
                    <UButton color="neutral" variant="ghost" @click="uploadOpen = false">Cancelar</UButton>
                    <UButton color="primary" :loading="committing" :disabled="!preview" @click="handleCommit">Crear borrador</UButton>
                </template>
            </UModal>

            <UModal v-model:open="copyOpen" title="Copiar tabla a un mes nuevo">
                <template #body>
                    <div class="space-y-4">
                        <USelect v-model="copyForm.sourceTableId" :options="store.tables.map((t) => ({ label: t.name, value: t.id }))" label="Tabla origen" />
                        <UInput v-model="copyForm.effectiveFrom" type="date" label="Vigencia desde (día 1)" />
                        <UInput v-model="copyForm.name" label="Nombre (opcional)" />
                    </div>
                </template>
                <template #footer>
                    <UButton color="neutral" variant="ghost" @click="copyOpen = false">Cancelar</UButton>
                    <UButton color="primary" @click="handleCopy">Copiar</UButton>
                </template>
            </UModal>

            <UModal v-model:open="detailOpen" title="Conceptos de la tabla">
                <template #body>
                    <div v-if="selectedTable" class="max-h-96 overflow-auto">
                        <table class="w-full text-xs">
                            <thead>
                                <tr class="text-left">
                                    <th class="p-1">Código</th>
                                    <th class="p-1">Campo 103</th>
                                    <th class="p-1">Tarifa</th>
                                    <th class="p-1">Concepto</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="rate in selectedTable.rates" :key="rate.id">
                                    <td class="p-1 font-mono">{{ rate.code }}</td>
                                    <td class="p-1">{{ rate.form_103_field }}</td>
                                    <td class="p-1">{{ rate.rate ?? rate.rate_expression }}</td>
                                    <td class="p-1">{{ rate.label }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </UModal>
        </AppPage>
    </AppShell>
</template>
