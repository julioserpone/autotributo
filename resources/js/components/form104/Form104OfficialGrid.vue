<script setup lang="ts">
import { computed, ref } from 'vue';

import { formatSriAmount, formatSriRate } from '@/lib/form104';
import type {
    Form104LayoutBlock,
    Form104LayoutCountRow,
    Form104LayoutGroup,
    Form104LayoutRow,
    Form104Line,
} from '@/stores/form104';

/**
 * Réplica del formulario 104 oficial del SRI.
 *
 * Respeta la distribución del portal: barras azules de acordeón, subtítulos
 * azul oscuro con los casilleros al extremo derecho, filas grises para los
 * casilleros que el SRI bloquea o que no aplican, filas naranjas de totales,
 * códigos en celdas celestes y cifras con dos decimales en cajas blancas. Las
 * filas de ventas y compras conservan las tres columnas (Valor bruto, Valor
 * neto e Impuesto generado) y los valores sugeridos se muestran junto a su
 * casillero, tal como en el portal.
 *
 * Las cifras llegan calculadas desde la API (`lines`); aquí solo se decide su
 * presentación. Si el período está abierto, el contador puede confirmar una
 * cifra y el componente emite el casillero al contenedor. Todos los casilleros
 * son editables salvo los totales en naranja (`style: 'total'`), que el SRI
 * calcula: las filas grises son campos no obligatorios que el contribuyente
 * completa cuando su perfil los exige.
 */
const props = withDefaults(
    defineProps<{
        layout: Form104LayoutGroup[];
        lines: Form104Line[];
        editable?: boolean;
        loading?: boolean;
    }>(),
    {
        editable: false,
        loading: false,
    },
);

const emit = defineEmits<{
    (event: 'override', line: Form104Line): void;
    (event: 'clear-override', line: Form104Line): void;
}>();

const editingField = ref<string | null>(null);
const editingValue = ref('');
const editingError = ref('');

const byField = computed(() => new Map(props.lines.map((line) => [line.field, line])));

function isCountRow(row: Form104LayoutRow | Form104LayoutCountRow): row is Form104LayoutCountRow {
    return 'left' in row;
}

function lineFor(field: string | null | undefined): Form104Line | undefined {
    return field === null || field === undefined ? undefined : byField.value.get(field);
}

function fieldIsVisible(field: string | null | undefined): boolean {
    const line = lineFor(field);

    return line !== undefined && line.visible !== false;
}

function rowHasVisibleField(row: Form104LayoutRow): boolean {
    return row.cells.some((field) => fieldIsVisible(field));
}

function countRowHasVisibleField(row: Form104LayoutCountRow): boolean {
    return fieldIsVisible(row.left?.field) || fieldIsVisible(row.right?.field);
}

function blockFields(block: Form104LayoutBlock): string[] {
    return block.rows.flatMap((row) => {
        if (isCountRow(row)) {
            return [row.left?.field, row.right?.field]
                .filter((field): field is string => Boolean(field));
        }

        return row.cells.filter((field): field is string => field !== null);
    });
}

function blockIsVisible(block: Form104LayoutBlock): boolean {
    return blockFields(block).some((field) => fieldIsVisible(field));
}

function rowIsShown(row: Form104LayoutRow): boolean {
    // Las filas condicionales (diferimiento, zonas afectadas, pago previo) solo
    // se dibujan cuando el perfil habilita sus casilleros. El resto se mantiene
    // —aunque esté en gris— porque el SRI lo muestra igual.
    return !row.hidden_unless_visible || rowHasVisibleField(row);
}

/**
 * Acordeones del período, con sus bloques y filas aplicables.
 *
 * Un grupo condicional (turismo, exportaciones, retenciones) desaparece si el
 * perfil no habilita ninguno de sus casilleros; los grupos fijos se mantienen
 * completos aunque sus cifras estén pendientes, como en el portal.
 */
const visibleGroups = computed(() =>
    props.layout
        .filter((group) => group.blocks.some((block) => blockIsVisible(block)))
        .map((group) => ({
            ...group,
            blocks: group.blocks
                .map((block) => ({
                    ...block,
                    rows: block.rows.filter((row) => (
                        isCountRow(row) ? countRowHasVisibleField(row) : rowIsShown(row)
                    )),
                }))
                .filter((block) => block.rows.length > 0),
        }))
        .filter((group) => group.blocks.length > 0),
);

function hintClass(row: Form104LayoutRow): string {
    if (isDarkRow(row)) {
        return 'text-white/80';
    }

    // Sobre el total naranja el texto secundario debe seguir siendo oscuro
    // también en tema oscuro (el fondo naranja no cambia a claro).
    if (row.style === 'total') {
        return 'text-slate-900/75';
    }

    return 'text-slate-600 dark:text-slate-300';
}

function suggestedLabelClass(row: Form104LayoutRow): string {
    if (isDarkRow(row)) {
        return 'text-white/90';
    }

    return row.style === 'total'
        ? 'text-slate-900/80'
        : 'text-[#5b6b8c] dark:text-sky-300';
}

function suggestedValueClass(row: Form104LayoutRow): string {
    if (isDarkRow(row)) {
        return 'text-white';
    }

    return row.style === 'total'
        ? 'text-slate-950'
        : 'text-[#0b3c87] dark:text-sky-200';
}

function rowBackground(row: Form104LayoutRow): string {
    switch (row.style) {
        case 'bar':
            return 'bg-[#1b3a8f] text-white dark:bg-[#0f2a6b] dark:text-slate-50';
        case 'total':
            return 'bg-[#f7c56f] text-slate-900 dark:bg-[#c98a2e] dark:text-slate-950';
        case 'subtotal':
            return 'bg-[#dcdcdc] text-slate-900 dark:bg-slate-600 dark:text-slate-50';
        case 'label':
            return 'bg-white text-slate-900 dark:bg-slate-900 dark:text-slate-100';
        default:
            return row.muted
                ? 'bg-[#eaeaea] text-slate-700 dark:bg-slate-700/70 dark:text-slate-200'
                : 'bg-white text-slate-900 dark:bg-slate-900 dark:text-slate-100';
    }
}

function isDarkRow(row: Form104LayoutRow): boolean {
    return row.style === 'bar';
}

function codeCellClass(row: Form104LayoutRow): string {
    if (row.style === 'bar') {
        return 'bg-transparent text-white';
    }

    if (row.style === 'total') {
        return 'bg-transparent text-slate-900 dark:text-slate-950';
    }

    if (row.style === 'subtotal') {
        return 'bg-transparent text-slate-900 dark:text-slate-50';
    }

    return 'bg-[#cde3f8] text-[#173a63] dark:bg-[#1e3a5f] dark:text-sky-200';
}

function valueCellClass(row: Form104LayoutRow): string {
    if (row.style === 'bar') {
        return 'border-[#8b95a3] bg-white text-slate-900 dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50';
    }

    if (row.style === 'total') {
        return 'border-[#8a6a2f] bg-[#f7c56f] text-slate-900 dark:border-[#8a6a2f] dark:bg-[#c98a2e] dark:text-slate-950';
    }

    return 'border-[#8b95a3] bg-white text-slate-900 dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50';
}

/** El SRI solo bloquea los totales en naranja; el resto se edita si el período está abierto. */
function rowIsLocked(row: Form104LayoutRow): boolean {
    return row.style === 'total' || row.locked === true;
}

/** Cifra con el formato del portal; `0.00` cuando el casillero no aplica. */
function displayValue(field: string | null | undefined): string {
    if (field === null) {
        return '';
    }

    const line = lineFor(field);

    if (line === undefined) {
        return '—';
    }

    if (line.data_type === 'count') {
        return line.value_cents === null ? '0' : String(line.value_cents);
    }

    if (line.data_type === 'rate') {
        return line.rate === null ? '—' : formatSriRate(line.rate);
    }

    if (line.visible === false) {
        return formatSriAmount(0);
    }

    return line.value_cents === null ? '—' : formatSriAmount(line.value_cents);
}

function lineTitle(field: string | null | undefined): string {
    const line = lineFor(field);

    return line?.note ?? line?.label ?? '';
}

function canEdit(field: string | null | undefined, row: Form104LayoutRow): field is string {
    const line = lineFor(field);

    if (props.editable === false
        || rowIsLocked(row)
        || line === undefined
        || line.visible === false
        || line.readonly === true) {
        return false;
    }

    // La tarifa (203) y los contadores (111-119) se muestran como porcentaje o
    // entero, pero el SRI los trata como numéricos: son editables.
    return true;
}

/** Valor de un casillero sin interpretar: la cifra tal cual se declara. */
function rawValue(field: string): string {
    const line = lineFor(field);

    if (line === undefined) {
        return '';
    }

    if (line.data_type === 'count') {
        return line.value_cents === null ? '0' : String(line.value_cents);
    }

    if (line.data_type === 'rate') {
        return line.rate === null ? '' : line.rate;
    }

    return line.value_cents === null ? '' : (line.value_cents / 100).toFixed(2);
}

function startEdit(field: string): void {
    editingField.value = field;
    editingValue.value = rawValue(field);
    editingError.value = '';
}

function cancelEdit(): void {
    editingField.value = null;
    editingValue.value = '';
    editingError.value = '';
}

/** Solo se aceptan valores numéricos: signo opcional, dígitos y hasta dos decimales. */
function approveEdit(field: string): void {
    const line = lineFor(field);
    const normalized = editingValue.value.trim().replace(',', '.');

    if (line === undefined) {
        cancelEdit();

        return;
    }

    const isCount = line.data_type === 'count';
    const isRate = line.data_type === 'rate';
    const pattern = isCount
        ? /^\d+$/
        : isRate
            ? /^\d+(\.\d{1,6})?$/
            : /^-?\d+(\.\d{1,2})?$/;

    if (normalized === '' || ! pattern.test(normalized)) {
        editingError.value = isCount
            ? 'Ingresa un número entero.'
            : isRate
                ? 'Ingresa un número mayor o igual a cero con hasta seis decimales.'
                : 'Ingresa un valor numérico con hasta dos decimales.';

        return;
    }

    const valueCents = isCount
        ? Number(normalized)
        : isRate
            ? Math.round(Number(normalized) * 1_000_000)
            : Math.round(Number(normalized) * 100);

    if (! Number.isFinite(valueCents)) {
        editingError.value = 'Ingresa un valor numérico válido.';

        return;
    }

    cancelEdit();
    emit('override', { ...line, value_cents: valueCents, rate: isRate ? normalized : line.rate });
}

function onEditKeydown(event: KeyboardEvent, field: string): void {
    if (event.key === 'Enter') {
        event.preventDefault();
        approveEdit(field);
    } else if (event.key === 'Escape') {
        event.preventDefault();
        cancelEdit();
    }
}

function overrideLabel(field: string): string {
    return lineFor(field)?.overridden === true
        ? `Retirar la confirmación del casillero ${field}`
        : `Confirmar el casillero ${field}`;
}

function suggestedValue(row: Form104LayoutRow): string {
    const field = row.cells.find((cell) => {
        const line = lineFor(cell);

        return line !== undefined && line.value_cents !== null && line.data_type !== 'rate';
    });

    return field === undefined || field === null ? '—' : displayValue(field);
}

function handleOverride(field: string): void {
    const line = lineFor(field);

    if (line === undefined) {
        return;
    }

    if (line.overridden) {
        emit('clear-override', line);

        return;
    }

    if (editingField.value === field) {
        approveEdit(field);

        return;
    }

    startEdit(field);
}
</script>

<template>
  <div
    v-if="loading"
    class="space-y-3"
    role="status"
    aria-live="polite"
  >
    <div
      v-for="index in 3"
      :key="index"
      class="h-24 animate-pulse rounded-md bg-elevated"
    />
    <span class="sr-only">Cargando el formulario oficial…</span>
  </div>

  <div
    v-else-if="visibleGroups.length === 0"
    class="rounded-md border border-default bg-elevated/50 p-4 text-sm text-muted"
  >
    El período no tiene casilleros habilitados para el perfil seleccionado.
  </div>

  <div
    v-else
    class="space-y-3"
  >
    <details
      v-for="group in visibleGroups"
      :key="group.key"
      open
      class="overflow-hidden rounded-md border border-[#9fb3cc] bg-white shadow-sm dark:border-slate-600 dark:bg-slate-900"
    >
      <summary class="flex cursor-pointer list-none items-center gap-2 bg-[#3f6fb5] px-3 py-2.5 text-sm font-bold uppercase tracking-wide text-white sm:px-4 dark:bg-[#1f3f7a]">
        <UIcon
          name="i-lucide-chevron-down"
          class="size-4 shrink-0"
        />
        <span>{{ group.title }}</span>
      </summary>

      <div class="px-2 py-2 sm:px-3 sm:py-3">
        <p
          v-if="group.note"
          class="mx-auto flex max-w-4xl items-start justify-center gap-2 px-2 py-2 text-center text-[11px] leading-snug text-slate-600 italic dark:text-slate-300"
        >
          <UIcon
            name="i-lucide-info"
            class="mt-0.5 size-3.5 shrink-0"
          />
          <span>{{ group.note }}</span>
        </p>

        <div
          v-for="block in group.blocks"
          :key="block.key"
          class="mt-2 first:mt-0"
        >
          <!-- Ventas y compras: etiqueta + (código, valor) por columna. -->
          <div
            v-if="block.kind === 'table'"
            class="overflow-x-auto"
          >
            <table class="w-full min-w-[940px] border-collapse text-[12px] leading-tight">
              <colgroup>
                <col>
                <col class="w-11">
                <col class="w-32">
                <col class="w-11">
                <col class="w-32">
                <col class="w-11">
                <col class="w-32">
              </colgroup>
              <thead>
                <tr class="bg-[#0b2d8f] text-white dark:bg-[#0a2266]">
                  <th class="px-2 py-1.5 text-left text-[11px] font-bold uppercase">
                    {{ block.title }}
                  </th>
                  <th
                    v-for="column in block.columns"
                    :key="column.key"
                    colspan="2"
                    class="border-l border-white/30 px-2 py-1 text-right align-bottom"
                  >
                    <span class="block text-[11px] font-bold">{{ column.label }}</span>
                    <span
                      v-if="column.subtitle"
                      class="block text-[10px] font-normal"
                    >{{ column.subtitle }}</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in block.rows"
                  :key="row.key"
                  class="border-t border-[#d0d6de] dark:border-slate-600"
                  :class="rowBackground(row as Form104LayoutRow)"
                >
                  <th
                    scope="row"
                    class="px-2 py-1 text-left align-middle font-normal"
                    :class="(row as Form104LayoutRow).indent ? 'pl-8' : ''"
                  >
                    <span :class="(row as Form104LayoutRow).bold ? 'font-bold' : ''">
                      {{ (row as Form104LayoutRow).label }}
                    </span>
                    <span
                      v-if="(row as Form104LayoutRow).hint"
                      class="ml-2 whitespace-nowrap text-[11px] italic"
                      :class="hintClass(row as Form104LayoutRow)"
                    >{{ (row as Form104LayoutRow).hint }}</span>
                    <span
                      v-if="(row as Form104LayoutRow).suggested"
                      class="ml-2 float-right whitespace-nowrap text-[11px]"
                      :class="suggestedLabelClass(row as Form104LayoutRow)"
                    >
                      Valor sugerido:
                      <b :class="suggestedValueClass(row as Form104LayoutRow)">{{ suggestedValue(row as Form104LayoutRow) }}</b>
                    </span>
                  </th>

                  <template
                    v-for="(field, index) in (row as Form104LayoutRow).cells"
                    :key="`${(row as Form104LayoutRow).key}-${index}`"
                  >
                    <td
                      class="border-l border-[#c6ccd6] px-1 py-0.5 text-center align-middle font-mono text-[10px] font-semibold dark:border-slate-600"
                      :class="codeCellClass(row as Form104LayoutRow)"
                    >
                      {{ field ?? '' }}
                    </td>
                    <td
                      class="px-1 py-0.5 align-middle"
                      :class="rowBackground(row as Form104LayoutRow)"
                    >
                      <div
                        v-if="field"
                        class="flex items-center justify-end gap-1"
                      >
                        <template v-if="editingField === field">
                          <input
                            :value="editingValue"
                            type="text"
                            inputmode="decimal"
                            :aria-label="`Valor numérico del casillero ${field}`"
                            class="min-w-[5.5rem] flex-1 rounded-sm border px-2 py-0.5 text-right font-mono text-[12px] tabular-nums outline-none focus:border-[#1b3a8f] focus:ring-1 focus:ring-[#1b3a8f]"
                            :class="valueCellClass(row as Form104LayoutRow)"
                            @input="editingValue = ($event.target as HTMLInputElement).value"
                            @keydown="onEditKeydown($event, field)"
                            @blur="cancelEdit()"
                          >
                          <UButton
                            icon="i-lucide-check"
                            color="primary"
                            variant="solid"
                            size="xs"
                            class="size-5 shrink-0"
                            :aria-label="`Guardar el casillero ${field}`"
                            @mousedown.prevent
                            @click="approveEdit(field)"
                          />
                        </template>
                        <span
                          v-else
                          class="min-w-[5.5rem] flex-1 border px-2 py-0.5 text-right font-mono text-[12px] tabular-nums"
                          :class="[valueCellClass(row as Form104LayoutRow), (row as Form104LayoutRow).bold ? 'font-bold' : '']"
                          :title="lineTitle(field)"
                        >{{ displayValue(field) }}</span>
                        <UButton
                          v-if="canEdit(field, row as Form104LayoutRow)"
                          :icon="lineFor(field)?.overridden ? 'i-lucide-undo-2' : 'i-lucide-pencil-line'"
                          color="neutral"
                          variant="ghost"
                          size="xs"
                          class="size-5 shrink-0 text-slate-500 dark:text-slate-300"
                          :aria-label="overrideLabel(field)"
                          :title="lineFor(field)?.overridden ? 'Retirar la confirmación' : 'Editar cifra'"
                          @click="handleOverride(field)"
                        />
                      </div>
                      <p
                        v-if="editingField === field && editingError"
                        class="px-1 text-right text-[10px] text-error"
                      >
                        {{ editingError }}
                      </p>
                    </td>
                  </template>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Liquidación, resumen, retenciones y totales: una sola columna. -->
          <div
            v-else-if="block.kind === 'single' || block.kind === 'bars'"
            class="overflow-x-auto"
          >
            <table class="w-full min-w-[620px] table-fixed border-collapse text-[12px] leading-tight">
              <colgroup>
                <col>
                <col class="w-12">
                <col class="w-40">
              </colgroup>
              <thead v-if="block.title">
                <tr class="bg-[#0b2d8f] text-white dark:bg-[#0a2266]">
                  <th
                    colspan="3"
                    class="px-2 py-1.5 text-left text-[11px] font-bold uppercase"
                  >
                    {{ block.title }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in block.rows"
                  :key="row.key"
                  class="border-t border-[#d0d6de] dark:border-slate-600"
                  :class="rowBackground(row as Form104LayoutRow)"
                >
                  <template v-if="(row as Form104LayoutRow).cells.length === 0">
                    <th
                      :colspan="3"
                      scope="row"
                      class="px-2 py-1 text-left align-middle"
                      :class="(row as Form104LayoutRow).bold ? 'font-bold' : 'font-normal'"
                    >
                      <span>{{ (row as Form104LayoutRow).label }}</span>
                      <span
                        v-if="(row as Form104LayoutRow).hint"
                        class="ml-2 text-[11px] italic"
                        :class="hintClass(row as Form104LayoutRow)"
                      >{{ (row as Form104LayoutRow).hint }}</span>
                    </th>
                  </template>

                  <template v-else>
                    <th
                      scope="row"
                      class="px-2 py-1 text-left align-middle font-normal"
                      :class="(row as Form104LayoutRow).indent ? 'pl-8' : ''"
                    >
                      <span :class="(row as Form104LayoutRow).bold ? 'font-bold' : ''">
                        {{ (row as Form104LayoutRow).label }}
                      </span>
                      <span
                        v-if="(row as Form104LayoutRow).hint"
                        class="ml-2 text-[11px] italic"
                        :class="hintClass(row as Form104LayoutRow)"
                      >{{ (row as Form104LayoutRow).hint }}</span>
                      <span
                        v-if="(row as Form104LayoutRow).suggested"
                        class="ml-2 float-right text-[11px]"
                        :class="suggestedLabelClass(row as Form104LayoutRow)"
                      >
                        Valor sugerido:
                        <b :class="suggestedValueClass(row as Form104LayoutRow)">{{ suggestedValue(row as Form104LayoutRow) }}</b>
                      </span>
                    </th>
                    <td
                      class="border-l border-[#c6ccd6] px-1 py-0.5 text-center align-middle font-mono text-[10px] font-semibold dark:border-slate-600"
                      :class="codeCellClass(row as Form104LayoutRow)"
                    >
                      {{ (row as Form104LayoutRow).cells[0] }}
                    </td>
                    <td
                      class="px-1 py-0.5 align-middle"
                      :class="rowBackground(row as Form104LayoutRow)"
                    >
                      <div class="flex items-center justify-end gap-1">
                        <template v-if="editingField === (row as Form104LayoutRow).cells[0]">
                          <input
                            :value="editingValue"
                            type="text"
                            inputmode="decimal"
                            :aria-label="`Valor numérico del casillero ${(row as Form104LayoutRow).cells[0]}`"
                            class="min-w-[6rem] flex-1 rounded-sm border px-2 py-0.5 text-right font-mono text-[12px] tabular-nums outline-none focus:border-[#1b3a8f] focus:ring-1 focus:ring-[#1b3a8f]"
                            :class="valueCellClass(row as Form104LayoutRow)"
                            @input="editingValue = ($event.target as HTMLInputElement).value"
                            @keydown="onEditKeydown($event, (row as Form104LayoutRow).cells[0] as string)"
                            @blur="cancelEdit()"
                          >
                          <UButton
                            icon="i-lucide-check"
                            color="primary"
                            variant="solid"
                            size="xs"
                            class="size-5 shrink-0"
                            :aria-label="`Guardar el casillero ${(row as Form104LayoutRow).cells[0]}`"
                            @mousedown.prevent
                            @click="approveEdit((row as Form104LayoutRow).cells[0] as string)"
                          />
                        </template>
                        <span
                          v-else
                          class="min-w-[6rem] flex-1 border px-2 py-0.5 text-right font-mono text-[12px] tabular-nums"
                          :class="[valueCellClass(row as Form104LayoutRow), (row as Form104LayoutRow).bold ? 'font-bold' : '']"
                          :title="lineTitle((row as Form104LayoutRow).cells[0])"
                        >{{ displayValue((row as Form104LayoutRow).cells[0]) }}</span>
                        <UButton
                          v-if="canEdit((row as Form104LayoutRow).cells[0], row as Form104LayoutRow)"
                          :icon="lineFor((row as Form104LayoutRow).cells[0])?.overridden ? 'i-lucide-undo-2' : 'i-lucide-pencil-line'"
                          color="neutral"
                          variant="ghost"
                          size="xs"
                          class="size-5 shrink-0 text-slate-500 dark:text-slate-300"
                          :aria-label="overrideLabel((row as Form104LayoutRow).cells[0] as string)"
                          :title="lineFor((row as Form104LayoutRow).cells[0])?.overridden ? 'Retirar la confirmación' : 'Editar cifra'"
                          @click="handleOverride((row as Form104LayoutRow).cells[0] as string)"
                        />
                      </div>
                      <p
                        v-if="editingField === (row as Form104LayoutRow).cells[0] && editingError"
                        class="px-1 text-right text-[10px] text-error"
                      >
                        {{ editingError }}
                      </p>
                    </td>
                  </template>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Comprobantes del período: dos pares etiqueta/casillero. -->
          <div
            v-else-if="block.kind === 'counts'"
            class="overflow-x-auto"
          >
            <table class="w-full min-w-[760px] border-collapse text-[12px] leading-tight">
              <tbody>
                <tr
                  v-for="row in block.rows"
                  :key="row.key"
                  class="border-t border-[#d0d6de] first:border-t-0"
                  :class="(row as Form104LayoutCountRow).muted ? 'bg-[#eaeaea] dark:bg-slate-700/70' : 'bg-white dark:bg-slate-900'"
                >
                  <template v-if="(row as Form104LayoutCountRow).right">
                    <th
                      scope="row"
                      class="w-[38%] px-2 py-1 text-left align-middle font-normal"
                    >
                      {{ (row as Form104LayoutCountRow).left?.label }}
                    </th>
                    <td class="w-11 bg-[#cde3f8] px-1 py-0.5 text-center font-mono text-[10px] font-semibold text-[#173a63] dark:bg-[#1e3a5f] dark:text-sky-200">
                      {{ (row as Form104LayoutCountRow).left?.field }}
                    </td>
                    <td class="w-24 px-1 py-0.5">
                      <div class="flex items-center justify-end gap-1">
                        <template v-if="editingField === (row as Form104LayoutCountRow).left?.field">
                          <input
                            :value="editingValue"
                            type="text"
                            inputmode="numeric"
                            class="min-w-0 flex-1 rounded-sm border border-[#8b95a3] bg-white px-2 py-0.5 text-right font-mono text-[12px] tabular-nums text-slate-900 outline-none dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50"
                            :aria-label="`Valor numérico del casillero ${(row as Form104LayoutCountRow).left?.field}`"
                            @input="editingValue = ($event.target as HTMLInputElement).value"
                            @keydown="onEditKeydown($event, ((row as Form104LayoutCountRow).left?.field) as string)"
                            @blur="cancelEdit()"
                          >
                          <UButton
                            icon="i-lucide-check"
                            color="primary"
                            variant="solid"
                            size="xs"
                            class="size-5 shrink-0"
                            :aria-label="`Guardar el casillero ${(row as Form104LayoutCountRow).left?.field}`"
                            @mousedown.prevent
                            @click="approveEdit(((row as Form104LayoutCountRow).left?.field) as string)"
                          />
                        </template>
                        <template v-else>
                          <span class="block flex-1 border border-[#8b95a3] bg-white px-2 py-0.5 text-right font-mono text-[12px] tabular-nums text-slate-900 dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50">
                            {{ displayValue((row as Form104LayoutCountRow).left?.field ?? null) }}
                          </span>
                          <UButton
                            v-if="canEdit((row as Form104LayoutCountRow).left?.field, row as Form104LayoutRow)"
                            :icon="lineFor((row as Form104LayoutCountRow).left?.field)?.overridden ? 'i-lucide-undo-2' : 'i-lucide-pencil-line'"
                            color="neutral"
                            variant="ghost"
                            size="xs"
                            class="size-5 shrink-0 text-slate-500 dark:text-slate-300"
                            :aria-label="overrideLabel(((row as Form104LayoutCountRow).left?.field) as string)"
                            :title="lineFor((row as Form104LayoutCountRow).left?.field)?.overridden ? 'Retirar la confirmación' : 'Editar cifra'"
                            @click="handleOverride(((row as Form104LayoutCountRow).left?.field) as string)"
                          />
                        </template>
                      </div>
                    </td>
                    <th
                      scope="row"
                      class="px-2 py-1 text-left align-middle font-normal"
                    >
                      {{ (row as Form104LayoutCountRow).right?.label }}
                    </th>
                    <td class="w-11 bg-[#cde3f8] px-1 py-0.5 text-center font-mono text-[10px] font-semibold text-[#173a63] dark:bg-[#1e3a5f] dark:text-sky-200">
                      {{ (row as Form104LayoutCountRow).right?.field }}
                    </td>
                    <td class="w-24 px-1 py-0.5">
                      <div class="flex items-center justify-end gap-1">
                        <template v-if="editingField === (row as Form104LayoutCountRow).right?.field">
                          <input
                            :value="editingValue"
                            type="text"
                            inputmode="numeric"
                            class="min-w-0 flex-1 rounded-sm border border-[#8b95a3] bg-white px-2 py-0.5 text-right font-mono text-[12px] tabular-nums text-slate-900 outline-none dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50"
                            :aria-label="`Valor numérico del casillero ${(row as Form104LayoutCountRow).right?.field}`"
                            @input="editingValue = ($event.target as HTMLInputElement).value"
                            @keydown="onEditKeydown($event, ((row as Form104LayoutCountRow).right?.field) as string)"
                            @blur="cancelEdit()"
                          >
                          <UButton
                            icon="i-lucide-check"
                            color="primary"
                            variant="solid"
                            size="xs"
                            class="size-5 shrink-0"
                            :aria-label="`Guardar el casillero ${(row as Form104LayoutCountRow).right?.field}`"
                            @mousedown.prevent
                            @click="approveEdit(((row as Form104LayoutCountRow).right?.field) as string)"
                          />
                        </template>
                        <template v-else>
                          <span class="block flex-1 border border-[#8b95a3] bg-white px-2 py-0.5 text-right font-mono text-[12px] tabular-nums text-slate-900 dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50">
                            {{ displayValue((row as Form104LayoutCountRow).right?.field ?? null) }}
                          </span>
                          <UButton
                            v-if="canEdit((row as Form104LayoutCountRow).right?.field, row as Form104LayoutRow)"
                            :icon="lineFor((row as Form104LayoutCountRow).right?.field)?.overridden ? 'i-lucide-undo-2' : 'i-lucide-pencil-line'"
                            color="neutral"
                            variant="ghost"
                            size="xs"
                            class="size-5 shrink-0 text-slate-500 dark:text-slate-300"
                            :aria-label="overrideLabel(((row as Form104LayoutCountRow).right?.field) as string)"
                            :title="lineFor((row as Form104LayoutCountRow).right?.field)?.overridden ? 'Retirar la confirmación' : 'Editar cifra'"
                            @click="handleOverride(((row as Form104LayoutCountRow).right?.field) as string)"
                          />
                        </template>
                      </div>
                    </td>
                  </template>

                  <template v-else>
                    <th
                      colspan="4"
                      scope="row"
                      class="px-2 py-1 text-left align-middle font-normal"
                    >
                      {{ (row as Form104LayoutCountRow).left?.label }}
                    </th>
                    <td class="w-11 bg-[#cde3f8] px-1 py-0.5 text-center font-mono text-[10px] font-semibold text-[#173a63] dark:bg-[#1e3a5f] dark:text-sky-200">
                      {{ (row as Form104LayoutCountRow).left?.field }}
                    </td>
                    <td class="w-24 px-1 py-0.5">
                      <div class="flex items-center justify-end gap-1">
                        <template v-if="editingField === (row as Form104LayoutCountRow).left?.field">
                          <input
                            :value="editingValue"
                            type="text"
                            inputmode="numeric"
                            class="min-w-0 flex-1 rounded-sm border border-[#8b95a3] bg-white px-2 py-0.5 text-right font-mono text-[12px] tabular-nums text-slate-900 outline-none dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50"
                            :aria-label="`Valor numérico del casillero ${(row as Form104LayoutCountRow).left?.field}`"
                            @input="editingValue = ($event.target as HTMLInputElement).value"
                            @keydown="onEditKeydown($event, ((row as Form104LayoutCountRow).left?.field) as string)"
                            @blur="cancelEdit()"
                          >
                          <UButton
                            icon="i-lucide-check"
                            color="primary"
                            variant="solid"
                            size="xs"
                            class="size-5 shrink-0"
                            :aria-label="`Guardar el casillero ${(row as Form104LayoutCountRow).left?.field}`"
                            @mousedown.prevent
                            @click="approveEdit(((row as Form104LayoutCountRow).left?.field) as string)"
                          />
                        </template>
                        <template v-else>
                          <span class="block flex-1 border border-[#8b95a3] bg-white px-2 py-0.5 text-right font-mono text-[12px] tabular-nums text-slate-900 dark:border-slate-500 dark:bg-slate-800 dark:text-slate-50">
                            {{ displayValue((row as Form104LayoutCountRow).left?.field ?? null) }}
                          </span>
                          <UButton
                            v-if="canEdit((row as Form104LayoutCountRow).left?.field, row as Form104LayoutRow)"
                            :icon="lineFor((row as Form104LayoutCountRow).left?.field)?.overridden ? 'i-lucide-undo-2' : 'i-lucide-pencil-line'"
                            color="neutral"
                            variant="ghost"
                            size="xs"
                            class="size-5 shrink-0 text-slate-500 dark:text-slate-300"
                            :aria-label="overrideLabel(((row as Form104LayoutCountRow).left?.field) as string)"
                            :title="lineFor((row as Form104LayoutCountRow).left?.field)?.overridden ? 'Retirar la confirmación' : 'Editar cifra'"
                            @click="handleOverride(((row as Form104LayoutCountRow).left?.field) as string)"
                          />
                        </template>
                      </div>
                    </td>
                  </template>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </details>
  </div>
</template>
