<script setup lang="ts">
import { computed } from 'vue';

import { formatCents } from '@/lib/dashboard';
import type { Form104Coverage, Form104CoverageStatus } from '@/stores/form104';

/**
 * Diagnóstico de cobertura por casillero del 104 (F5-09h).
 *
 * Muestra solo datos agregados y códigos: el backend no envía PII. Sirve para
 * saber qué falta antes de habilitar el cierre de la declaración.
 */
const props = withDefaults(defineProps<{
    coverage: Form104Coverage | null;
    loading?: boolean;
    error?: string | null;
    title?: string;
    showRetry?: boolean;
}>(), {
    loading: false,
    error: null,
    title: 'Diagnóstico de cobertura',
    showRetry: true,
});

const emit = defineEmits<{
    (event: 'retry'): void;
}>();

const statusColor: Record<Form104CoverageStatus, 'success' | 'warning' | 'info' | 'error' | 'neutral'> = {
    calculated: 'success',
    provisional: 'warning',
    manual: 'info',
    no_source: 'error',
    not_applicable: 'neutral',
};

const blockerLabels: Record<string, string> = {
    period_missing: 'El período no existe o no tiene agregados.',
    aggregation_not_completed: 'Los agregados del período no están completados.',
    iva_nature_pending: 'Hay líneas con naturaleza IVA pendiente.',
    classification_pending: 'Hay líneas con clasificación de gasto pendiente.',
    carry_forward_missing: 'Falta el arrastre de la declaración cerrada anterior.',
    profile_not_confirmed: 'El cuestionario del período no está confirmado.',
    validation_errors: 'Existen validaciones del SRI con severidad de error.',
    lines_without_source: 'Hay casilleros sin fuente de datos.',
    provisional_lines: 'Hay casilleros provisionales que requieren firma del contador.',
    iva_nature_reconciliation_mismatch: 'La naturaleza IVA no concilia con la cabecera.',
};

const missingLabels: Record<string, string> = {
    source_missing: 'Sin fuente de datos',
    signoff_required: 'Requiere firma del contador',
    iva_nature_pending: 'Naturaleza IVA pendiente',
    carry_forward_missing: 'Arrastre pendiente',
    payment_type_missing: 'Forma de pago sin dato',
    manual_capture: 'Captura manual pendiente',
};

const pendingLines = computed(
    () => props.coverage?.lines.filter(
        (line) => line.status !== 'calculated' && line.status !== 'not_applicable',
    ) ?? [],
);

const summaryCards = computed(() => {
    const summary = props.coverage?.summary;

    if (!summary) {
        return [];
    }

    return [
        { label: 'Calculados', value: summary.calculated, color: 'success' as const },
        { label: 'Provisionales', value: summary.provisional, color: 'warning' as const },
        { label: 'Manuales', value: summary.manual, color: 'info' as const },
        { label: 'Sin fuente', value: summary.no_source, color: 'error' as const },
        { label: 'No aplica', value: summary.not_applicable, color: 'neutral' as const },
    ];
});

function missingLabel(code: string): string {
    return missingLabels[code] ?? code;
}
</script>

<template>
  <section class="rounded-lg border border-default bg-elevated/50 p-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 class="text-sm font-medium text-highlighted">
          {{ title }}
        </h2>
        <p
          v-if="coverage"
          class="mt-0.5 text-xs text-muted"
        >
          {{ coverage.period.period_label }} · Cobertura {{ coverage.summary.coverage_percent }}%
          <span v-if="coverage.declaration">
            · versión {{ coverage.declaration.version }} ({{ coverage.declaration.status_label }})
          </span>
        </p>
      </div>
      <UButton
        v-if="showRetry"
        color="neutral"
        variant="outline"
        size="xs"
        icon="i-lucide-refresh-cw"
        label="Actualizar cobertura"
        :loading="loading"
        @click="emit('retry')"
      />
    </div>

    <div
      v-if="loading && !coverage"
      class="mt-3 flex items-center gap-2 text-xs text-muted"
      role="status"
      aria-live="polite"
    >
      <UIcon
        name="i-lucide-loader-2"
        class="size-4 animate-spin"
      />
      Calculando cobertura…
    </div>

    <UAlert
      v-else-if="error"
      color="error"
      variant="soft"
      icon="i-lucide-alert-circle"
      class="mt-3"
      title="No se pudo cargar la cobertura"
      :description="error"
    />

    <div
      v-else-if="coverage"
      class="mt-3 space-y-3"
    >
      <dl class="grid grid-cols-2 gap-2 sm:grid-cols-5">
        <div
          v-for="card in summaryCards"
          :key="card.label"
          class="rounded-md border border-default bg-elevated/60 px-3 py-2"
        >
          <dt class="text-2xs uppercase tracking-wider text-dimmed">
            {{ card.label }}
          </dt>
          <dd class="mt-0.5 text-base font-semibold tabular-nums text-highlighted">
            {{ card.value }}
          </dd>
        </div>
      </dl>

      <UAlert
        v-if="coverage.closure.ready"
        color="success"
        variant="soft"
        icon="i-lucide-circle-check"
        title="Sin pendientes bloqueantes"
        description="Los casilleros calculados y confirmados cubren el formulario para este período."
      />
      <UAlert
        v-else
        color="warning"
        variant="soft"
        icon="i-lucide-list-x"
        title="Pendientes antes de habilitar el cierre"
      >
        <template #description>
          <ul class="mt-1 list-disc space-y-0.5 pl-4 text-xs">
            <li
              v-for="blocker in coverage.closure.blockers"
              :key="blocker"
            >
              {{ blockerLabels[blocker] ?? blocker }}
            </li>
          </ul>
        </template>
      </UAlert>

      <div class="grid gap-2 text-xs sm:grid-cols-2">
        <div class="rounded-md border border-default bg-elevated/60 px-3 py-2">
          <p class="font-medium text-highlighted">
            Documentos e ítems
          </p>
          <p class="mt-1 text-muted">
            Emitidos {{ coverage.documents.issued }} ({{ coverage.documents.issued_cancelled }} anulados) ·
            Recibidos {{ coverage.documents.received }} ({{ coverage.documents.received_cancelled }} anulados) ·
            Retenciones recibidas {{ coverage.documents.withholdings_received }}
          </p>
          <p class="mt-1 text-muted">
            Ítems {{ coverage.documents.items_total }} · Naturaleza IVA pendiente
            {{ coverage.documents.items_iva_nature_pending }} · Clasificación pendiente
            {{ coverage.documents.items_classification_pending }}
          </p>
        </div>
        <div class="rounded-md border border-default bg-elevated/60 px-3 py-2">
          <p class="font-medium text-highlighted">
            Conciliación
          </p>
          <p class="mt-1 text-muted">
            Naturaleza IVA:
            <span class="font-medium text-highlighted">
              {{ coverage.reconciliation.iva_nature.balanced === null
                ? 'sin evaluar (pendiente)'
                : coverage.reconciliation.iva_nature.balanced ? 'cuadra' : 'no cuadra' }}
            </span>
          </p>
          <p class="mt-1 text-muted">
            Base pendiente: ventas {{ formatCents(coverage.reconciliation.pending_base_cents.sales) }} ·
            compras {{ formatCents(coverage.reconciliation.pending_base_cents.purchases) }}
          </p>
        </div>
      </div>

      <div
        v-if="coverage.gaps.length > 0"
        class="rounded-md border border-default bg-elevated/60 px-3 py-2"
      >
        <p class="text-xs font-medium text-highlighted">
          Qué falta
        </p>
        <ul class="mt-1 flex flex-wrap gap-1.5">
          <li
            v-for="gap in coverage.gaps"
            :key="gap.code"
          >
            <UBadge
              color="warning"
              variant="subtle"
              size="sm"
            >
              {{ gap.label }} · {{ gap.count }}
            </UBadge>
          </li>
        </ul>
      </div>

      <div
        v-if="coverage.comparison"
        class="rounded-md border border-default bg-elevated/60 px-3 py-2 text-xs"
      >
        <p class="font-medium text-highlighted">
          Comparación con el borrador actual
        </p>
        <p
          v-if="!coverage.comparison.has_differences"
          class="mt-1 text-muted"
        >
          La foto guardada coincide con el cálculo actual.
        </p>
        <ul
          v-else
          class="mt-1 space-y-1 text-muted"
        >
          <li
            v-for="difference in coverage.comparison.differences"
            :key="difference.field"
          >
            Casillero {{ difference.field }}: guardado
            {{ difference.saved_value_cents === null ? '—' : formatCents(difference.saved_value_cents) }}
            ({{ difference.saved_status }}) · actual
            {{ difference.current_value_cents === null ? '—' : formatCents(difference.current_value_cents) }}
            ({{ difference.current_status }})
          </li>
        </ul>
      </div>

      <div
        v-if="pendingLines.length > 0"
        class="overflow-x-auto"
      >
        <p class="mb-1.5 text-xs font-medium text-highlighted">
          Casilleros por revisar ({{ pendingLines.length }})
        </p>
        <table class="w-full text-left text-xs">
          <thead class="text-2xs uppercase tracking-wider text-dimmed">
            <tr>
              <th class="py-1 pr-2">
                Casillero
              </th>
              <th class="py-1 pr-2">
                Estado
              </th>
              <th class="py-1 pr-2">
                Falta
              </th>
              <th class="py-1">
                Nota
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="line in pendingLines"
              :key="line.field"
              class="border-t border-default align-top"
            >
              <td class="py-1.5 pr-2 font-mono text-highlighted">
                {{ line.field }}
              </td>
              <td class="py-1.5 pr-2">
                <UBadge
                  :color="statusColor[line.status]"
                  variant="subtle"
                  size="xs"
                >
                  {{ line.status_label }}
                </UBadge>
              </td>
              <td class="py-1.5 pr-2 text-muted">
                {{ line.missing.map(missingLabel).join(', ') || '—' }}
              </td>
              <td class="py-1.5 text-muted">
                {{ line.note ?? '—' }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</template>
