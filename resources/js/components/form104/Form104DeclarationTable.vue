<script setup lang="ts">
import type { Form104DeclarationMeta, Form104DeclarationSummary } from '@/stores/form104';

import { formatCents } from '@/lib/dashboard';
import {
    declarationStatusColor,
    declarationStatusLabel,
    periodKindLabel,
} from '@/lib/form104';

/**
 * Tabla de declaraciones previas del 104 (F5-09b).
 *
 * La fila muestra el período, la periodicidad, la versión, el estado y el
 * total a pagar que quedó guardado. «Ver» abre la foto persistida; «Editar»
 * solo aparece para un borrador, porque una declaración aprobada o presentada
 * es inmutable.
 */
const props = defineProps<{
    declarations: Form104DeclarationSummary[];
    meta: Form104DeclarationMeta | null;
    loading?: boolean;
    hasFilters?: boolean;
    canExport?: boolean;
    exportingKey?: string | null;
}>();

const emit = defineEmits<{
    (event: 'view', declaration: Form104DeclarationSummary): void;
    (event: 'edit', declaration: Form104DeclarationSummary): void;
    (event: 'export', declaration: Form104DeclarationSummary, format: 'pdf' | 'xlsx'): void;
    (event: 'page', page: number): void;
}>();

function isExporting(declarationId: number, format: 'pdf' | 'xlsx'): boolean {
    return props.exportingKey === `${declarationId}:${format}`;
}

function formatDate(value: string | null): string {
    if (value === null || value === '') {
        return '—';
    }

    return new Date(value).toLocaleDateString('es-EC', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}
</script>

<template>
  <section class="overflow-hidden rounded-lg border border-default bg-elevated/50">
    <div
      v-if="loading"
      class="flex items-center justify-center gap-2 p-8 text-sm text-muted"
      role="status"
      aria-live="polite"
    >
      <UIcon
        name="i-lucide-loader-2"
        class="size-4 animate-spin"
      />
      Cargando declaraciones…
    </div>

    <div
      v-else-if="declarations.length === 0"
      class="p-8 text-center text-sm text-muted"
    >
      <UIcon
        name="i-lucide-file-text"
        class="mx-auto mb-2 size-8 text-dimmed"
      />
      <p class="font-medium text-highlighted">
        {{ hasFilters ? 'No hay declaraciones que coincidan con los filtros' : 'Aún no hay declaraciones del 104' }}
      </p>
      <p class="mt-1 text-xs text-dimmed">
        {{ hasFilters
          ? 'Cambia el período, el tipo o el estado para ampliar la búsqueda.'
          : 'Crea la primera declaración para empezar el asistente.' }}
      </p>
    </div>

    <div
      v-else
      class="overflow-x-auto"
    >
      <table class="w-full text-sm">
        <thead class="border-b border-default bg-elevated text-xs uppercase tracking-wide text-dimmed">
          <tr>
            <th class="px-4 py-2 text-left font-medium">
              Período
            </th>
            <th class="hidden px-4 py-2 text-left font-medium sm:table-cell">
              Tipo
            </th>
            <th class="hidden px-4 py-2 text-left font-medium md:table-cell">
              Versión
            </th>
            <th class="px-4 py-2 text-left font-medium">
              Estado
            </th>
            <th class="hidden px-4 py-2 text-right font-medium md:table-cell">
              Total a pagar
            </th>
            <th class="hidden px-4 py-2 text-left font-medium lg:table-cell">
              Actualizada
            </th>
            <th class="px-4 py-2 text-right font-medium">
              Acciones
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-default">
          <tr
            v-for="declaration in declarations"
            :key="declaration.id"
            class="transition hover:bg-elevated/60"
          >
            <td class="px-4 py-3">
              <p class="font-medium text-highlighted">
                {{ declaration.period_label }}
              </p>
              <p class="mt-0.5 text-2xs text-dimmed sm:hidden">
                {{ periodKindLabel(declaration.period_kind) }} · v{{ declaration.version }}
                <span v-if="declaration.total_cents !== null">
                  · {{ formatCents(declaration.total_cents) }}
                </span>
              </p>
            </td>
            <td class="hidden px-4 py-3 text-muted sm:table-cell">
              {{ periodKindLabel(declaration.period_kind) }}
            </td>
            <td class="hidden px-4 py-3 font-mono text-xs text-muted md:table-cell">
              v{{ declaration.version }}
            </td>
            <td class="px-4 py-3">
              <UBadge
                :color="declarationStatusColor(declaration.status)"
                variant="subtle"
                size="sm"
              >
                {{ declarationStatusLabel(declaration.status) }}
              </UBadge>
            </td>
            <td class="hidden px-4 py-3 text-right font-mono text-xs tabular-nums text-highlighted md:table-cell">
              {{ declaration.total_cents === null ? '—' : formatCents(declaration.total_cents) }}
            </td>
            <td class="hidden px-4 py-3 text-xs text-muted lg:table-cell">
              {{ formatDate(declaration.updated_at ?? declaration.created_at) }}
            </td>
            <td class="px-4 py-3">
              <div class="flex flex-wrap items-center justify-end gap-1.5">
                <UButton
                  v-if="canExport"
                  color="neutral"
                  variant="outline"
                  size="xs"
                  icon="i-lucide-file-down"
                  label="PDF"
                  title="Exportar PDF"
                  :loading="isExporting(declaration.id, 'pdf')"
                  :disabled="exportingKey !== null"
                  @click="emit('export', declaration, 'pdf')"
                />
                <UButton
                  v-if="canExport"
                  color="neutral"
                  variant="outline"
                  size="xs"
                  icon="i-lucide-table-2"
                  label="Excel"
                  title="Exportar Excel"
                  :loading="isExporting(declaration.id, 'xlsx')"
                  :disabled="exportingKey !== null"
                  @click="emit('export', declaration, 'xlsx')"
                />
                <UButton
                  color="neutral"
                  variant="outline"
                  size="xs"
                  icon="i-lucide-eye"
                  label="Ver"
                  @click="emit('view', declaration)"
                />
                <UButton
                  v-if="declaration.editable"
                  color="primary"
                  variant="soft"
                  size="xs"
                  icon="i-lucide-pencil"
                  label="Editar"
                  @click="emit('edit', declaration)"
                />
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <footer
      v-if="!loading && meta !== null && meta.last_page > 1"
      class="flex flex-wrap items-center justify-between gap-2 border-t border-default px-4 py-2.5 text-xs text-muted"
    >
      <span>
        Página {{ meta.current_page }} de {{ meta.last_page }} · {{ meta.total }} declaraciones
      </span>
      <div class="flex items-center gap-1.5">
        <UButton
          color="neutral"
          variant="outline"
          size="xs"
          icon="i-lucide-chevron-left"
          label="Anterior"
          :disabled="meta.current_page <= 1"
          @click="emit('page', meta.current_page - 1)"
        />
        <UButton
          color="neutral"
          variant="outline"
          size="xs"
          trailing-icon="i-lucide-chevron-right"
          label="Siguiente"
          :disabled="meta.current_page >= meta.last_page"
          @click="emit('page', meta.current_page + 1)"
        />
      </div>
    </footer>
  </section>
</template>
