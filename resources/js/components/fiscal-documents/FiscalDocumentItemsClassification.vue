<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import { ApiError, deleteJson, patchJson, postJson } from '@/lib/api';
import { ivaNatureLabel, ivaNatureOptions, type IvaDirection } from '@/lib/ivaNature';
import type { FiscalDocumentItemApi } from '@/stores/fiscalDocuments';

/**
 * Líneas del comprobante con su clasificación y naturaleza IVA (F3-05/F5-09c).
 *
 * Muestra, por ítem, el estado de clasificación, la categoría asignada y —si
 * existe— la confianza del clasificador. La naturaleza IVA es una captura
 * humana explícita: nunca se infiere del código de porcentaje ni de la
 * tarifa, y solo un rol con permiso de revisión puede confirmarla.
 */
const props = withDefaults(defineProps<{
    items: FiscalDocumentItemApi[];
    loading?: boolean;
    documentId?: string;
    /** Dirección comercial del comprobante ('sales' | 'purchases'). */
    direction?: IvaDirection;
    canReview?: boolean;
    /** Puede guardar reglas explícitas del estudio (`rules.manage`). */
    canManageRules?: boolean;
}>(), {
    loading: false,
    documentId: '',
    direction: 'purchases',
    canReview: true,
    canManageRules: false,
});

const emit = defineEmits<{
    updated: [];
}>();

type StatusMeta = {
    label: string;
    color: 'success' | 'warning' | 'error' | 'neutral' | 'info';
    hint: string;
};

const STATUS: Record<string, StatusMeta> = {
    auto: {
        label: 'Automática',
        color: 'success',
        hint: 'Clasificada por una regla o por la IA con confianza suficiente.',
    },
    review: {
        label: 'En revisión',
        color: 'warning',
        hint: 'La IA propuso una categoría con confianza baja: requiere revisión.',
    },
    pending: {
        label: 'Sin clasificar',
        color: 'neutral',
        hint: 'No hay categoría de gasto asignada; esto no determina el derecho a crédito de IVA.',
    },
    manual: {
        label: 'Revisada',
        color: 'info',
        hint: 'Validada manualmente por un usuario.',
    },
};

const METHOD_LABELS: Record<string, string> = {
    rule: 'Regla',
    llm: 'IA',
    manual: 'Manual',
};

function statusOf(status: string): StatusMeta {
    return STATUS[status] ?? {
        label: status,
        color: 'neutral',
        hint: 'Estado de clasificación no reconocido.',
    };
}

/** `es-EC` formatea con `US$`; la bandeja muestra importes como `$115.00`. */
function money(cents: number): string {
    return `$${(cents / 100).toFixed(2)}`;
}

function confidence(is: number | null): string | null {
    return is === null ? null : `${Math.round(is * 100)} %`;
}

const summary = computed(() => {
    const counts: Record<string, number> = { auto: 0, review: 0, pending: 0, manual: 0 };

    for (const item of props.items) {
        const key = item.classification.status in counts ? item.classification.status : 'pending';
        counts[key] = (counts[key] ?? 0) + 1;
    }

    return counts;
});

const hasItems = computed(() => props.items.length > 0);

const natureOptions = computed(() => ivaNatureOptions(props.direction));

const natureSummary = computed(() => {
    let confirmed = 0;
    let pending = 0;

    for (const item of props.items) {
        if (item.iva_nature.status === 'confirmed' && item.iva_nature.value) {
            confirmed++;
        } else {
            pending++;
        }
    }

    return { confirmed, pending };
});

function natureLabelOf(item: FiscalDocumentItemApi): string | null {
    return ivaNatureLabel(props.direction, item.iva_nature.value);
}

const selected = ref<Record<number, string | undefined>>({});
const notes = ref<Record<number, string>>({});
const selectedLines = ref<number[]>([]);
const createRuleLines = ref<Record<number, boolean>>({});
const savingLine = ref<number | null>(null);
const revertingLine = ref<number | null>(null);
const savingBulk = ref(false);
const bulkNature = ref<string | undefined>(undefined);
const bulkNote = ref('');
const actionError = ref<string | null>(null);
const actionNotice = ref<string | null>(null);

watch(
    () => props.items,
    (items) => {
        const nextSelected: Record<number, string | undefined> = {};
        const nextNotes: Record<number, string> = {};

        for (const item of items) {
            nextSelected[item.line_number] = item.iva_nature.value ?? undefined;
            nextNotes[item.line_number] = item.iva_nature.note ?? '';
        }

        selected.value = nextSelected;
        notes.value = nextNotes;
        createRuleLines.value = {};

        const present = new Set(items.map((item) => item.line_number));
        selectedLines.value = selectedLines.value.filter((line) => present.has(line));
    },
    { immediate: true },
);

function selectNature(lineNumber: number, value: string | number | undefined): void {
    selected.value[lineNumber] = value === undefined || value === null || value === ''
        ? undefined
        : String(value);
}

function setNote(lineNumber: number, value: string | number | undefined): void {
    notes.value[lineNumber] = value === undefined || value === null ? '' : String(value);
}

function setCreateRule(lineNumber: number, checked: boolean): void {
    createRuleLines.value = { ...createRuleLines.value, [lineNumber]: checked };
}

function toggleLine(lineNumber: number, checked: boolean): void {
    if (checked) {
        if (!selectedLines.value.includes(lineNumber)) {
            selectedLines.value = [...selectedLines.value, lineNumber];
        }

        return;
    }

    selectedLines.value = selectedLines.value.filter((line) => line !== lineNumber);
}

function errorMessage(caught: unknown, fallback: string): string {
    if (caught instanceof ApiError) {
        const firstFieldError = Object.values(caught.errors).flat()[0];

        return firstFieldError ?? caught.message;
    }

    return caught instanceof Error ? caught.message : fallback;
}

async function confirmLine(item: FiscalDocumentItemApi): Promise<void> {
    const nature = selected.value[item.line_number];

    if (!nature || !props.documentId) {
        return;
    }

    savingLine.value = item.line_number;
    actionError.value = null;
    actionNotice.value = null;

    try {
        const note = (notes.value[item.line_number] ?? '').trim();
        const createRule = props.canManageRules && createRuleLines.value[item.line_number] === true;

        const response = await patchJson<{
            data: unknown;
            meta?: {
                rule_created?: boolean;
                rule_applied?: number;
                iva_nature_rule?: { match_type: string; pattern: string } | null;
            };
        }>(`/api/v1/fiscal_documents/${props.documentId}/items/${item.line_number}/iva-nature`, {
            iva_nature: nature,
            note: note === '' ? null : note,
            ...(createRule ? { create_rule: true } : {}),
        });

        if (createRule && response.meta?.iva_nature_rule) {
            const rule = response.meta.iva_nature_rule;
            const applied = response.meta.rule_applied ?? 0;
            const action = response.meta.rule_created ? 'creada' : 'actualizada';

            actionNotice.value = `Regla ${action} (${rule.match_type === 'main_code' ? 'código' : 'descripción'}: ${rule.pattern}). ${applied} ${applied === 1 ? 'línea pendiente actualizada' : 'líneas pendientes actualizadas'}.`;
        }

        emit('updated');
    } catch (caught: unknown) {
        actionError.value = errorMessage(caught, 'No se pudo confirmar la naturaleza IVA.');
    } finally {
        savingLine.value = null;
    }
}

async function revertLine(item: FiscalDocumentItemApi): Promise<void> {
    if (!props.documentId) {
        return;
    }

    revertingLine.value = item.line_number;
    actionError.value = null;
    actionNotice.value = null;

    try {
        await deleteJson(`/api/v1/fiscal_documents/${props.documentId}/items/${item.line_number}/iva-nature`);
        actionNotice.value = `Naturaleza IVA de la línea ${item.line_number} revertida a pendiente.`;
        emit('updated');
    } catch (caught: unknown) {
        actionError.value = errorMessage(caught, 'No se pudo revertir la naturaleza IVA.');
    } finally {
        revertingLine.value = null;
    }
}

async function confirmSelected(): Promise<void> {
    const nature = bulkNature.value;

    if (!nature || selectedLines.value.length === 0 || !props.documentId) {
        return;
    }

    savingBulk.value = true;
    actionError.value = null;

    try {
        const note = bulkNote.value.trim();
        const response = await postJson<{
            data: { updated: number; failed: Array<{ id: number; reason: string }> };
        }>(`/api/v1/fiscal_documents/${props.documentId}/items/iva-nature/bulk`, {
            items: selectedLines.value.map((lineNumber) => ({
                line_number: lineNumber,
                iva_nature: nature,
            })),
            ...(note === '' ? {} : { note }),
        });

        if (response.data.failed.length > 0) {
            const missing = response.data.failed.map((failure) => failure.id).join(', ');

            actionError.value = `Se confirmaron ${response.data.updated} líneas; no se encontraron las líneas ${missing}.`;
        }

        selectedLines.value = [];
        bulkNature.value = undefined;
        bulkNote.value = '';
        emit('updated');
    } catch (caught: unknown) {
        actionError.value = errorMessage(caught, 'No se pudieron confirmar las líneas seleccionadas.');
    } finally {
        savingBulk.value = false;
    }
}
</script>

<template>
  <section class="rounded-lg border border-default">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-default p-3">
      <div>
        <h3 class="text-xs font-medium text-highlighted">
          Líneas y clasificación
        </h3>
        <p class="mt-0.5 text-2xs text-muted">
          Categoría de gasto y naturaleza IVA confirmada por cada línea del comprobante.
        </p>
      </div>
      <div
        v-if="hasItems && !loading"
        class="flex flex-wrap items-center gap-1.5"
      >
        <UBadge
          v-for="key in (['auto', 'review', 'pending', 'manual'] as const)"
          :key="key"
          :color="statusOf(key).color"
          variant="subtle"
          size="sm"
          class="gap-1 text-2xs"
        >
          {{ statusOf(key).label }}: {{ summary[key] ?? 0 }}
        </UBadge>
        <UBadge
          :color="natureSummary.pending === 0 ? 'success' : 'warning'"
          variant="subtle"
          size="sm"
          class="text-2xs"
        >
          Naturaleza IVA: {{ natureSummary.confirmed }} confirmadas · {{ natureSummary.pending }} pendientes
        </UBadge>
      </div>
    </header>

    <div
      v-if="loading"
      class="space-y-2 p-3"
    >
      <div
        v-for="index in 3"
        :key="index"
        class="h-8 animate-pulse rounded bg-elevated"
      />
    </div>

    <p
      v-else-if="!hasItems"
      class="px-3 py-6 text-center text-xs text-muted"
    >
      Este comprobante no trae líneas de detalle.
    </p>

    <template v-else>
      <UAlert
        v-if="actionError"
        color="error"
        variant="soft"
        icon="i-lucide-alert-circle"
        :description="actionError"
        class="m-3"
      />

      <UAlert
        v-if="actionNotice"
        color="success"
        variant="soft"
        icon="i-lucide-check-circle-2"
        :description="actionNotice"
        class="m-3"
      />

      <div
        v-if="canReview && selectedLines.length > 0"
        class="flex flex-wrap items-center gap-2 border-b border-default bg-elevated/50 p-3"
      >
        <span class="text-2xs font-medium text-highlighted">
          {{ selectedLines.length }} {{ selectedLines.length === 1 ? 'línea seleccionada' : 'líneas seleccionadas' }}
        </span>
        <USelect
          :model-value="bulkNature ?? ''"
          :items="natureOptions"
          placeholder="Naturaleza IVA…"
          color="neutral"
          variant="outline"
          size="sm"
          class="w-56"
          :disabled="savingBulk"
          :ui="{ content: 'z-50' }"
          @update:model-value="(value: string) => (bulkNature = value === '' ? undefined : value)"
        />
        <UInput
          :model-value="bulkNote"
          placeholder="Nota de respaldo (opcional)"
          maxlength="500"
          size="sm"
          class="w-56"
          :disabled="savingBulk"
          @update:model-value="(value: string | number | undefined) => (bulkNote = value === undefined || value === null ? '' : String(value))"
        />
        <UButton
          color="primary"
          variant="solid"
          size="sm"
          label="Confirmar seleccionadas"
          icon="i-lucide-check"
          :loading="savingBulk"
          :disabled="!bulkNature || savingBulk"
          @click="confirmSelected"
        />
        <UButton
          color="neutral"
          variant="ghost"
          size="sm"
          label="Limpiar"
          :disabled="savingBulk"
          @click="selectedLines = []"
        />
      </div>

      <ul class="divide-y divide-default">
        <li
          v-for="item in items"
          :key="item.line_number"
          class="px-3 py-2.5"
        >
          <div class="flex items-start justify-between gap-3">
            <UCheckbox
              v-if="canReview && documentId"
              :model-value="selectedLines.includes(item.line_number)"
              :aria-label="`Seleccionar línea ${item.line_number}`"
              class="mt-0.5"
              @update:model-value="(checked: boolean | 'indeterminate') => toggleLine(item.line_number, checked === true)"
            />
            <div class="min-w-0 flex-1">
              <p class="text-xs font-medium text-highlighted">
                <span class="mr-1.5 font-mono text-2xs text-dimmed">{{ item.line_number }}</span>
                {{ item.description }}
              </p>
              <p class="mt-0.5 font-mono text-2xs text-dimmed">
                {{ item.quantity }} × {{ money(Number(item.unit_price)) }}
                <span v-if="item.main_code"> · {{ item.main_code }}</span>
              </p>
              <p
                v-for="(tax, index) in item.taxes"
                :key="`${tax.tax_code}-${tax.sri_percentage_code}-${index}`"
                class="mt-0.5 font-mono text-2xs text-dimmed"
              >
                Impuesto {{ tax.tax_code }}/{{ tax.sri_percentage_code }} ({{ tax.rate }} %):
                base {{ money(tax.base_cents) }}, valor {{ money(tax.amount_cents) }}
              </p>
            </div>
            <span class="shrink-0 font-mono text-xs tabular-nums text-highlighted">
              {{ money(Number(item.total_cents)) }}
            </span>
          </div>

          <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
            <UBadge
              :color="statusOf(item.classification.status).color"
              variant="subtle"
              size="sm"
              class="text-2xs"
              :title="statusOf(item.classification.status).hint"
            >
              {{ statusOf(item.classification.status).label }}
            </UBadge>

            <span
              v-if="item.classification.expense_category"
              class="rounded-md border border-default bg-elevated px-1.5 py-0.5 text-2xs text-highlighted"
            >
              {{ item.classification.expense_category.name }}
            </span>

            <span
              v-if="item.classification.method"
              class="text-2xs text-muted"
            >
              {{ METHOD_LABELS[item.classification.method] ?? item.classification.method }}
              <template v-if="confidence(item.classification.confidence)">
                · {{ confidence(item.classification.confidence) }}
              </template>
            </span>

            <RouterLink
              v-if="item.classification.status === 'review' || item.classification.status === 'pending'"
              :to="{ name: 'classifications' }"
              class="ml-auto text-2xs font-medium text-primary underline-offset-4 hover:underline"
            >
              Revisar
            </RouterLink>
          </div>

          <div class="mt-2 rounded-md border border-default bg-elevated/40 p-2">
            <div class="flex flex-wrap items-center gap-2">
              <span class="text-2xs font-medium uppercase tracking-wider text-dimmed">
                Naturaleza IVA
              </span>
              <UBadge
                v-if="item.iva_nature.status === 'confirmed'"
                color="success"
                variant="subtle"
                size="sm"
                class="text-2xs"
              >
                Naturaleza IVA confirmada
              </UBadge>
              <UBadge
                v-else
                color="warning"
                variant="subtle"
                size="sm"
                class="text-2xs"
              >
                Naturaleza IVA pendiente
              </UBadge>
              <UBadge
                v-if="item.iva_nature.status === 'confirmed' && item.iva_nature.source === 'rule'"
                color="info"
                variant="subtle"
                size="sm"
                class="text-2xs"
              >
                Aplicada por regla
              </UBadge>
              <UBadge
                v-else-if="item.iva_nature.status === 'confirmed'"
                color="neutral"
                variant="subtle"
                size="sm"
                class="text-2xs"
              >
                Captura manual
              </UBadge>
            </div>

            <p
              v-if="item.iva_nature.status === 'confirmed'"
              class="mt-1 text-2xs text-muted"
            >
              {{ natureLabelOf(item) }}
              <template v-if="item.iva_nature.source === 'rule' && item.iva_nature.rule">
                · Regla #{{ item.iva_nature.rule.id }}
                ({{ item.iva_nature.rule.match_type === 'main_code' ? 'código' : 'descripción' }}: {{ item.iva_nature.rule.pattern }})
              </template>
              <template v-if="item.iva_nature.reviewed_by">
                · Revisado por {{ item.iva_nature.reviewed_by.name }}
              </template>
              <template v-if="item.iva_nature.note">
                · {{ item.iva_nature.note }}
              </template>
            </p>

            <div
              v-if="canReview"
              class="mt-1.5 flex flex-wrap items-center gap-1.5"
            >
              <USelect
                :model-value="selected[item.line_number] ?? ''"
                :items="natureOptions"
                placeholder="Seleccionar naturaleza IVA"
                color="neutral"
                variant="outline"
                size="xs"
                class="w-full sm:w-64"
                :disabled="savingLine === item.line_number || savingBulk"
                :ui="{ content: 'z-50' }"
                @update:model-value="(value: string) => selectNature(item.line_number, value)"
              />
              <UInput
                :model-value="notes[item.line_number] ?? ''"
                placeholder="Nota de respaldo (opcional)"
                maxlength="500"
                size="xs"
                class="w-full sm:w-56"
                :disabled="savingLine === item.line_number || savingBulk"
                @update:model-value="(value: string | number | undefined) => setNote(item.line_number, value)"
              />
              <UButton
                color="primary"
                variant="soft"
                size="xs"
                label="Confirmar"
                icon="i-lucide-check"
                :loading="savingLine === item.line_number"
                :disabled="!selected[item.line_number] || savingLine !== null || savingBulk || revertingLine !== null"
                @click="confirmLine(item)"
              />
              <UButton
                v-if="item.iva_nature.status === 'confirmed'"
                color="neutral"
                variant="ghost"
                size="xs"
                label="Revertir a pendiente"
                icon="i-lucide-undo-2"
                :loading="revertingLine === item.line_number"
                :disabled="savingLine !== null || savingBulk || revertingLine !== null"
                @click="revertLine(item)"
              />
            </div>

            <div
              v-if="canReview && canManageRules"
              class="mt-1.5 text-2xs text-muted"
            >
              <UCheckbox
                :model-value="createRuleLines[item.line_number] === true"
                label="Crear regla del estudio y aplicar a pendientes en períodos abiertos"
                :disabled="savingLine === item.line_number || savingBulk || revertingLine !== null"
                @update:model-value="(checked: boolean | 'indeterminate') => setCreateRule(item.line_number, checked === true)"
              />
            </div>
          </div>
        </li>
      </ul>
    </template>
  </section>
</template>
