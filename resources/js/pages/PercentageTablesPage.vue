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
const yearFilter = ref<string>('all');
const preview = ref<RetentionPreview | null>(null);
const previewFile = ref<File | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const uploadOpen = ref(false);
const copyOpen = ref(false);

async function openCopy(): Promise<void> {
    await store.fetchAll();
    copyOpen.value = true;
}
const detailOpen = ref(false);
const selectedTable = ref<RetentionTable | null>(null);
const detailFilter = ref('');

const filteredRates = computed(() => {
    if (!selectedTable.value) {
        return [];
    }

    const needle = detailFilter.value.trim().toLowerCase();

    if (!needle) {
        return selectedTable.value.rates;
    }

    return selectedTable.value.rates.filter((rate) => {
        const haystack = [rate.code, rate.form_103_field ?? '', rate.rate ?? rate.rate_expression ?? '', rate.label]
            .join(' ')
            .toLowerCase();

        return haystack.includes(needle);
    });
});

const uploadForm = reactive({
    taxType: 'IR',
    month: '',
    year: '',
    sheet: '',
    baselineTableId: null as number | null,
    name: '',
    notes: '',
    fileName: '',
});

const uploadEffectiveFrom = computed(() => (uploadForm.month && uploadForm.year ? `${uploadForm.year}-${uploadForm.month}-01` : ''));

const uploadDuplicate = computed(() => {
    if (!uploadForm.month || !uploadForm.year) {
        return false;
    }

    const prefix = `${uploadForm.year}-${uploadForm.month}`;

    return store.tables.some((t) => t.effective_from.startsWith(prefix) && t.tax_type === uploadForm.taxType);
});

const uploadName = computed(() => {
    if (uploadForm.name) {
        return uploadForm.name;
    }

    if (uploadForm.month && uploadForm.year) {
        const monthNames = ['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
        const monthName = monthNames[Number(uploadForm.month) - 1] ?? uploadForm.month;

        return `Retenciones ${uploadForm.taxType} — ${monthName} ${uploadForm.year}`;
    }

    return '';
});

const copyForm = reactive({
    sourceTableId: 0,
    month: '',
    year: '',
});

const copyEffectiveFrom = computed(() => (copyForm.month && copyForm.year ? `${copyForm.year}-${copyForm.month}-01` : ''));

const copyDuplicate = computed(() => {
    if (!copyForm.month || !copyForm.year) {
        return false;
    }

    const prefix = `${copyForm.year}-${copyForm.month}`;

    return store.tables.some((t) => t.effective_from.startsWith(prefix) && t.id !== copyForm.sourceTableId);
});

const committing = ref(false);
const previewing = ref(false);

const availableYears = computed(() => {
    const years = new Set(store.tables.map((t) => t.effective_from.slice(0, 4)));
    const current = new Date().getFullYear();

    for (let y = 2024; y <= current + 1; y++) {
        years.add(String(y));
    }

    return [...years].sort().reverse();
});

const filteredTables = computed(() => {
    return store.tables.filter((t) => {
        if (taxTypeFilter.value && t.tax_type !== taxTypeFilter.value) {
            return false;
        }

        if (yearFilter.value && yearFilter.value !== 'all' && !t.effective_from.startsWith(yearFilter.value)) {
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
    uploadForm.fileName = file.name;
    previewing.value = true;

    try {
        preview.value = await store.preview(file, uploadForm.taxType, uploadEffectiveFrom.value || undefined, uploadForm.baselineTableId ?? undefined, uploadForm.sheet || undefined);

        if (!uploadForm.month && preview.value.effective_from) {
            uploadForm.month = preview.value.effective_from.slice(5, 7);
            uploadForm.year = preview.value.effective_from.slice(0, 4);
        }

        if (preview.value.sheets && preview.value.sheets.length > 0 && !uploadForm.sheet) {
            uploadForm.sheet = preview.value.sheet;
        }
    } catch (err) {
        toast.add({ title: 'Error al leer el archivo', description: err instanceof Error ? err.message : 'Error desconocido', color: 'error' });
        clearFile();
    } finally {
        previewing.value = false;
    }
}

function clearFile(): void {
    previewFile.value = null;
    preview.value = null;
    uploadForm.fileName = '';
    uploadForm.sheet = '';
    const input = document.querySelector('input[type="file"]') as HTMLInputElement | null;

    if (input) {
        input.value = '';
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
            effective_from: uploadEffectiveFrom.value || preview.value.effective_from,
            name: uploadName.value || `Retenciones ${uploadForm.taxType}`,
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

async function handleCopy(): Promise<void> {
    if (!copyForm.sourceTableId || !copyForm.month || !copyForm.year || copyDuplicate.value) {
        return;
    }

    const effectiveFrom = copyEffectiveFrom.value;

    try {
        const table = await store.copy(copyForm.sourceTableId, effectiveFrom);
        toast.add({ title: 'Tabla copiada en borrador', description: table.name, color: 'success' });
        copyOpen.value = false;
        copyForm.sourceTableId = 0;
        copyForm.month = '';
        copyForm.year = '';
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
    detailFilter.value = '';
    selectedTable.value = await store.fetchOne(table.id);
    detailOpen.value = true;
}

</script>

<template>
  <AppShell>
    <AppPage
      title="Tabla de porcentajes"
      description="Cargue, copie y active las tablas de porcentajes por mes y año."
    >
      <div class="mb-4 flex flex-wrap items-center gap-3">
        <USelect
          v-model="taxTypeFilter"
          :items="[
            { label: 'Impuesto a la Renta', value: 'IR' },
            { label: 'IVA', value: 'IVA' },
          ]"
          class="w-48"
        />
        <USelect
          v-model="yearFilter"
          :items="[{ label: 'Todos los años', value: 'all' }, ...availableYears.map((y) => ({ label: y, value: y }))]"
          class="w-40"
        />
      </div>
      <div class="mb-4 flex flex-wrap items-center gap-3">
        <UButton
          color="primary"
          icon="i-lucide-upload"
          @click="uploadOpen = true"
        >
          Cargar Excel
        </UButton>
        <UButton
          color="neutral"
          variant="soft"
          icon="i-lucide-copy"
          @click="openCopy"
        >
          Copiar tabla
        </UButton>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr class="text-left text-xs uppercase text-muted">
              <th class="p-2">
                Tabla
              </th>
              <th class="p-2">
                Vigencia desde
              </th>
              <th class="p-2">
                Vigencia hasta
              </th>
              <th class="p-2">
                Estado
              </th>
              <th class="p-2" />
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in filteredTables"
              :key="row.id"
              class="border-t border-default"
            >
              <td class="p-2">
                <span>{{ row.name }}</span>
                <span class="ml-1 text-xs text-muted">({{ row.row_count }} filas)</span>
              </td>
              <td class="p-2 font-mono text-xs">
                {{ row.effective_from }}
              </td>
              <td class="p-2 font-mono text-xs">
                {{ row.effective_to ?? '—' }}
              </td>
              <td class="p-2">
                <UBadge
                  :color="statusColor(row.status) as any"
                  size="md"
                >
                  {{ row.status_label }}
                </UBadge>
              </td>
              <td class="p-2">
                <div class="flex gap-1">
                  <UButton
                    size="xs"
                    variant="ghost"
                    icon="i-lucide-eye"
                    @click="openDetail(row)"
                  />
                  <UButton
                    v-if="row.status === 'draft'"
                    size="xs"
                    color="success"
                    variant="soft"
                    icon="i-lucide-check"
                    @click="handleActivate(row)"
                  />
                  <UButton
                    size="xs"
                    color="error"
                    variant="ghost"
                    icon="i-lucide-trash-2"
                    @click="handleDelete(row)"
                  />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <UModal
        v-model:open="uploadOpen"
        title="Cargar tabla desde Excel"
      >
        <template #body>
          <div class="space-y-4">
            <USelect
              v-model="uploadForm.taxType"
              :items="[{ label: 'Impuesto a la Renta (IR)', value: 'IR' }, { label: 'IVA', value: 'IVA' }]"
              label="Tipo de tabla de porcentajes"
            />

            <div class="grid grid-cols-2 gap-3">
              <USelect
                v-model="uploadForm.month"
                :items="[
                  { label: 'Enero', value: '01' }, { label: 'Febrero', value: '02' },
                  { label: 'Marzo', value: '03' }, { label: 'Abril', value: '04' },
                  { label: 'Mayo', value: '05' }, { label: 'Junio', value: '06' },
                  { label: 'Julio', value: '07' }, { label: 'Agosto', value: '08' },
                  { label: 'Septiembre', value: '09' }, { label: 'Octubre', value: '10' },
                  { label: 'Noviembre', value: '11' }, { label: 'Diciembre', value: '12' },
                ]"
                label="Mes"
                placeholder="Mes"
              />
              <USelect
                v-model="uploadForm.year"
                :items="availableYears.map((y: string) => ({ label: y, value: y }))"
                label="Año"
                placeholder="Año"
              />
            </div>
            <p class="text-xs text-muted">
              Seleccione el mes y año a los que corresponde el archivo del SRI. El archivo puede contener varias hojas; podrá elegir cuál cargar.
            </p>
            <UAlert
              v-if="uploadDuplicate"
              color="warning"
              variant="soft"
              title="Ya existe una tabla para ese mes, año y tipo"
              description="Elija otro mes o año, o elimine la tabla existente antes de cargar."
            />

            <UInput
              v-model="uploadForm.name"
              :placeholder="uploadName"
              label="Nombre de la tabla (opcional)"
              class="w-full"
            />

            <div>
              <label class="mb-1 block text-sm font-medium">Archivo Excel (.xls o .xlsx)</label>
              <div class="flex items-center gap-2">
                <input
                  ref="fileInput"
                  type="file"
                  accept=".xls,.xlsx"
                  class="sr-only"
                  @change="handlePreview"
                >
                <UButton
                  v-if="!uploadForm.fileName"
                  color="neutral"
                  variant="soft"
                  icon="i-lucide-file-up"
                  @click="fileInput?.click()"
                >
                  Seleccionar archivo
                </UButton>
                <span
                  v-else
                  class="text-sm text-muted"
                >{{ uploadForm.fileName }}</span>
                <UButton
                  v-if="uploadForm.fileName"
                  size="xs"
                  color="error"
                  variant="ghost"
                  @click="clearFile"
                >
                  Quitar
                </UButton>
              </div>
              <p class="mt-1 text-xs text-muted">
                Solo se aceptan archivos publicados por el SRI (deben contener la columna «Código del Anexo»).
              </p>
            </div>
            <USelect
              v-if="preview && preview.sheets && preview.sheets.length > 1"
              v-model="uploadForm.sheet"
              :items="preview.sheets.map((s: string) => ({ label: s, value: s }))"
              label="Hoja del Excel a cargar"
            />
            <div
              v-if="previewing"
              class="text-sm text-muted"
            >
              Leyendo archivo…
            </div>
            <div
              v-if="preview"
              class="space-y-2 text-sm"
            >
              <p><strong>{{ preview.row_count }}</strong> filas leídas de la hoja «{{ preview.sheet }}».</p>
              <p>Añadidas: {{ preview.diff.added.length }} · Modificadas: {{ preview.diff.changed.length }} · Eliminadas: {{ preview.diff.removed.length }} · Sin cambios: {{ preview.diff.unchanged }}.</p>
            </div>
            <UTextarea
              v-model="uploadForm.notes"
              label="Observaciones"
              class="w-full"
              :ui="{ base: 'resize-none' }"
            />
          </div>
        </template>
        <template #footer>
          <UButton
            color="neutral"
            variant="ghost"
            @click="uploadOpen = false"
          >
            Cancelar
          </UButton>
          <UButton
            color="primary"
            :loading="committing"
            :disabled="!preview || !!uploadDuplicate"
            @click="handleCommit"
          >
            Crear borrador
          </UButton>
        </template>
      </UModal>

      <UModal
        v-model:open="copyOpen"
        title="Copiar tabla a un mes nuevo"
        class="sm:max-w-lg"
        @update:open="(open: boolean) => { if (!open) { copyForm.sourceTableId = 0; copyForm.month = ''; copyForm.year = ''; } }"
      >
        <template #body>
          <div class="space-y-4">
            <USelect
              v-model="copyForm.sourceTableId"
              :items="[{ label: '— Seleccione una tabla —', value: 0 }, ...store.tables.map((t) => ({ label: t.name, value: t.id }))]"
              label="Tabla origen"
              class="w-full"
              :ui="{ content: 'w-96' }"
            />
            <div class="grid grid-cols-2 gap-3">
              <USelect
                v-model="copyForm.month"
                :items="[
                  { label: 'Enero', value: '01' }, { label: 'Febrero', value: '02' },
                  { label: 'Marzo', value: '03' }, { label: 'Abril', value: '04' },
                  { label: 'Mayo', value: '05' }, { label: 'Junio', value: '06' },
                  { label: 'Julio', value: '07' }, { label: 'Agosto', value: '08' },
                  { label: 'Septiembre', value: '09' }, { label: 'Octubre', value: '10' },
                  { label: 'Noviembre', value: '11' }, { label: 'Diciembre', value: '12' },
                ]"
                label="Mes"
                placeholder="Mes"
              />
              <USelect
                v-model="copyForm.year"
                :items="availableYears.map((y) => ({ label: y, value: y }))"
                label="Año"
                placeholder="Año"
              />
            </div>
            <UAlert
              v-if="copyDuplicate"
              color="warning"
              variant="soft"
              title="Ya existe una tabla para ese mes y año"
              description="Elija otro mes o año, o elimine la tabla existente antes de copiar."
            />
            <p
              v-if="store.tables.length === 0"
              class="text-xs text-muted"
            >
              No hay tablas registradas todavía.
            </p>
          </div>
        </template>
        <template #footer>
          <UButton
            color="neutral"
            variant="ghost"
            @click="copyOpen = false"
          >
            Cancelar
          </UButton>
          <UButton
            color="primary"
            :disabled="!copyForm.sourceTableId || !copyForm.month || !copyForm.year || !!copyDuplicate"
            @click="handleCopy"
          >
            Copiar
          </UButton>
        </template>
      </UModal>

      <UModal
        v-model:open="detailOpen"
        title="Conceptos de la tabla"
        class="sm:max-w-5xl"
      >
        <template #body>
          <div
            v-if="selectedTable"
            class="space-y-3"
          >
            <UInput
              v-model="detailFilter"
              placeholder="Filtrar por código ATS, campo 103, tarifa o concepto"
              class="w-full"
            />
            <div class="max-h-[60vh] overflow-auto">
              <table class="w-full text-xs table-fixed">
                <thead class="sticky top-0 bg-elevated">
                  <tr class="text-center">
                    <th class="w-24 border border-default p-2">
                      Código ATS
                    </th>
                    <th class="w-32 border border-default p-2">
                      Campo 103
                    </th>
                    <th class="w-32 border border-default p-2">
                      Tarifa
                    </th>
                    <th class="border border-default p-2">
                      Concepto
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="rate in filteredRates"
                    :key="rate.id"
                    class="border-t border-default"
                  >
                    <td class="w-24 border border-default p-2 font-mono">
                      {{ rate.code }}
                    </td>
                    <td class="w-32 border border-default p-2 font-mono">
                      {{ rate.form_103_field ?? '—' }}
                    </td>
                    <td class="w-32 border border-default p-2 text-right font-mono tabular-nums">
                      <template v-if="rate.rate !== null">
                        {{ Number(rate.rate).toFixed(2) }}
                      </template>
                      <template v-else>
                        {{ rate.rate_expression ?? '—' }}
                      </template>
                    </td>
                    <td class="border border-default p-2">
                      {{ rate.label }}
                    </td>
                  </tr>
                </tbody>
              </table>
              <p
                v-if="filteredRates.length === 0"
                class="p-2 text-xs text-muted"
              >
                Sin resultados para el filtro.
              </p>
            </div>
          </div>
        </template>
      </UModal>
    </AppPage>
  </AppShell>
</template>
