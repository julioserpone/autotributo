<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';

import { useToast } from '@nuxt/ui/composables/useToast';
import AppPage from '@/components/layout/AppPage.vue';
import AppShell from '@/layouts/AppShell.vue';
import type { RetentionPreview, RetentionTable } from '@/stores/percentageTables';
import { usePercentageTableStore } from '@/stores/percentageTables';

const store = usePercentageTableStore();
const toast = useToast();

const taxTypeFilter = ref<string>('IR');
const yearFilter = ref<string>('');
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
});

const committing = ref(false);
const previewing = ref(false);

const availableYears = computed(() => {
    const years = new Set(store.tables.map((t) => t.effective_from.slice(0, 4)));

    return [...years].sort().reverse();
});

const filteredTables = computed(() => {
    return store.tables.filter((t) => {
        if (taxTypeFilter.value && t.tax_type !== taxTypeFilter.value) {
            return false;
        }

        if (yearFilter.value && !t.effective_from.startsWith(yearFilter.value)) {
            return false;
        }

        return true;
    });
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
            ...(uploadForm.notes ? { notes: uploadForm.notes } : {}),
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

const copyDuplicate = computed(() => {
    if (!copyForm.effectiveFrom) {
        return false;
    }

    const month = copyForm.effectiveFrom.slice(0, 7);

    return store.tables.some((t) => t.effective_from.startsWith(month) && (!copyForm.sourceTableId || t.id !== copyForm.sourceTableId));
});

async function handleCopy(): Promise<void> {
    if (!copyForm.sourceTableId || !copyForm.effectiveFrom || copyDuplicate.value) {
        return;
    }

    const effectiveFrom = `${copyForm.effectiveFrom.slice(0, 7)}-01`;

    try {
        const table = await store.copy(copyForm.sourceTableId, effectiveFrom);
        toast.add({ title: 'Tabla copiada en borrador', description: table.name, color: 'success' });
        copyOpen.value = false;
        copyForm.sourceTableId = null;
        copyForm.effectiveFrom = '';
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

</script>

<template>
    <AppShell>
        <AppPage title="Tabla de porcentajes" description="Cargue, copie y active las tablas de porcentajes por mes y año.">
            <div class="mb-4 flex flex-wrap items-center gap-3">
                <USelect
                    v-model="taxTypeFilter"
                    :options="[
                        { label: 'Impuesto a la Renta', value: 'IR' },
                        { label: 'IVA', value: 'IVA' },
                    ]"
                    class="w-56"
                />
                <USelect
                    v-model="yearFilter"
                    :options="[{ label: 'Todos los años', value: '' }, ...availableYears.map((y) => ({ label: y, value: y }))]"
                    class="w-40"
                />
                <UButton color="primary" icon="i-lucide-upload" @click="uploadOpen = true">
                    Cargar Excel
                </UButton>
                <UButton color="neutral" variant="soft" icon="i-lucide-copy" @click="copyOpen = true">
                    Copiar tabla
                </UButton>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase text-muted">
                            <th class="p-2">Tabla</th>
                            <th class="p-2">Vigencia desde</th>
                            <th class="p-2">Vigencia hasta</th>
                            <th class="p-2">Estado</th>
                            <th class="p-2">Filas</th>
                            <th class="p-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in filteredTables" :key="row.id" class="border-t border-default">
                            <td class="p-2">{{ row.name }}</td>
                            <td class="p-2 font-mono text-xs">{{ row.effective_from }}</td>
                            <td class="p-2 font-mono text-xs">{{ row.effective_to ?? '—' }}</td>
                            <td class="p-2">
                                <UBadge :color="statusColor(row.status) as any">{{ row.status_label }}</UBadge>
                            </td>
                            <td class="p-2">{{ row.row_count }}</td>
                            <td class="p-2">
                                <div class="flex gap-2">
                                    <UButton size="xs" variant="ghost" @click="openDetail(row)">Ver</UButton>
                                    <UButton v-if="row.status === 'draft'" size="xs" color="success" variant="soft" @click="handleActivate(row)">Activar</UButton>
                                    <UButton size="xs" color="error" variant="ghost" @click="handleDelete(row)">Eliminar</UButton>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <UModal v-model:open="uploadOpen" title="Cargar tabla desde Excel">
                <template #body>
                    <div class="space-y-4">
                        <USelect v-model="uploadForm.taxType" :options="[{ label: 'Impuesto a la Renta (IR)', value: 'IR' }, { label: 'IVA', value: 'IVA' }]" label="Tipo de impuesto" />
                        <UInput v-model="uploadForm.effectiveFrom" type="date" label="Vigencia desde (día 1 del mes)" />
                        <UInput v-model="uploadForm.name" label="Nombre de la tabla" />
                        <UTextarea v-model="uploadForm.notes" label="Notas" />
                        <div>
                            <label class="mb-1 block text-sm font-medium">Archivo Excel (.xls o .xlsx)</label>
                            <input type="file" accept=".xls,.xlsx" class="block w-full text-sm" @change="handlePreview" />
                            <p class="mt-1 text-xs text-muted">Seleccione el archivo de porcentajes publicado por el SRI.</p>
                        </div>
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
                        <USelect v-model="copyForm.sourceTableId" :options="store.tables.map((t) => ({ label: t.name, value: t.id }))" label="Tabla origen" placeholder="Seleccione una tabla" />
                        <UInput v-model="copyForm.effectiveFrom" type="month" label="Mes y año de la nueva tabla" />
                        <UAlert v-if="copyDuplicate" color="warning" variant="soft" title="Ya existe una tabla para ese mes y año" description="Elija otro mes o elimine la tabla existente antes de copiar." />
                    </div>
                </template>
                <template #footer>
                    <UButton color="neutral" variant="ghost" @click="copyOpen = false">Cancelar</UButton>
                    <UButton color="primary" :disabled="!copyForm.sourceTableId || !copyForm.effectiveFrom || !!copyDuplicate" @click="handleCopy">Copiar</UButton>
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
