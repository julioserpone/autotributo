<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';

import AppShell from '@/layouts/AppShell.vue';
import AppPage from '@/components/layout/AppPage.vue';
import CompanyRequiredEmptyState from '@/components/companies/CompanyRequiredEmptyState.vue';
import DashboardPeriodPicker from '@/components/dashboard/DashboardPeriodPicker.vue';
import { useCompanyStore } from '@/stores/company';
import { useForm103Store } from '@/stores/form103';
import { declarationStatusLabel } from '@/lib/form104';
import { formatCents } from '@/lib/dashboard';

const companyStore = useCompanyStore();
const store = useForm103Store();

const emptyStateReady = computed(
    () => companyStore.loaded && !companyStore.loading && !companyStore.hasCompany,
);

const draft = computed(() => store.draft);
const declaration = computed(() => store.declaration);

const requiresReason = computed(
    () => declaration.value !== null && declaration.value.status !== 'draft',
);

const changeReason = ref('');
const filedReference = ref('');

async function refresh(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        return;
    }

    await store.fetchDraft(companyId);
    await store.fetchDeclaration(companyId);
}

async function saveDraft(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        return;
    }

    if (requiresReason.value && changeReason.value.trim() === '') {
        store.lifecycleError = 'Indica el motivo del cambio para generar una versión nueva.';

        return;
    }

    const ok = await store.saveDraft(companyId, changeReason.value);

    if (ok) {
        changeReason.value = '';
        await store.fetchDraft(companyId);
    }
}

async function move(action: 'submit' | 'request-changes' | 'approve' | 'file'): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null || declaration.value === null) {
        return;
    }

    const ok = await store.transitionDeclaration(companyId, declaration.value.id, action, {
        reason: changeReason.value,
        ...(action === 'file' ? { filed_reference: filedReference.value } : {}),
    });

    if (ok) {
        changeReason.value = '';
        filedReference.value = '';
        await store.fetchDraft(companyId);
    }
}

function changePeriod(payload: { year: number; month: number }): void {
    store.setPeriod(payload.year, payload.month);
}

onMounted(async () => {
    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    await refresh();
});

watch(
    () => [companyStore.activeCompany?.id, store.year, store.month],
    () => {
        void refresh();
    },
);
</script>

<template>
  <AppShell>
    <AppPage title="Formulario 103">
      <template #actions>
        <UButton
          color="primary"
          variant="soft"
          size="sm"
          icon="i-lucide-save"
          :label="requiresReason ? 'Guardar nueva versión' : 'Guardar borrador'"
          class="h-8"
          :loading="store.saving"
          :disabled="!companyStore.hasCompany"
          @click="saveDraft"
        />
      </template>

      <CompanyRequiredEmptyState
        v-if="emptyStateReady"
        description="Sin empresas no hay retenciones que consolidar en el 103."
      />

      <template v-else>
        <UAlert
          v-if="store.error"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo cargar el formulario"
          :description="store.error"
        />

        <UAlert
          v-if="store.declaration"
          color="success"
          variant="soft"
          icon="i-lucide-save"
          :title="`Declaración guardada · versión ${store.declaration.version}`"
          :description="`Estado ${declarationStatusLabel(store.declaration.status)}.`"
        />

        <section
          v-if="declaration"
          class="rounded-lg border border-default bg-elevated/50 p-4"
        >
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 class="text-sm font-medium text-highlighted">
                Ciclo de vida de la declaración
              </h2>
              <UBadge
                :color="declaration.status === 'approved' ? 'success' : declaration.status === 'filed' ? 'primary' : declaration.status === 'in_review' ? 'warning' : 'info'"
                variant="subtle"
                size="sm"
              >
                {{ declaration.status_label }}
              </UBadge>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <UButton
                v-if="declaration.status === 'draft'"
                color="primary"
                size="sm"
                icon="i-lucide-send"
                label="Enviar a revisión"
                :loading="store.transitioningAction === 'submit'"
                @click="move('submit')"
              />
              <template v-else-if="declaration.status === 'in_review'">
                <UButton
                  color="success"
                  size="sm"
                  icon="i-lucide-check"
                  label="Aprobar"
                  :loading="store.transitioningAction === 'approve'"
                  @click="move('approve')"
                />
                <UButton
                  color="neutral"
                  variant="outline"
                  size="sm"
                  icon="i-lucide-undo-2"
                  label="Solicitar cambios"
                  :loading="store.transitioningAction === 'request-changes'"
                  @click="move('request-changes')"
                />
              </template>
              <UButton
                v-else-if="declaration.status === 'approved'"
                color="primary"
                size="sm"
                icon="i-lucide-file-check-2"
                label="Registrar presentación"
                :loading="store.transitioningAction === 'file'"
                @click="move('file')"
              />
            </div>
          </div>
          <UAlert
            v-if="store.lifecycleError"
            color="error"
            variant="soft"
            icon="i-lucide-triangle-alert"
            class="mt-3"
            title="No se pudo cambiar el estado"
            :description="store.lifecycleError"
          />
        </section>

        <article
          v-if="draft"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-default bg-elevated/50 px-4 py-3"
        >
          <div>
            <p class="text-sm font-medium text-highlighted">
              {{ draft.company.legal_name }}
            </p>
            <p class="font-mono text-2xs text-muted">
              RUC {{ draft.company.ruc }}
            </p>
          </div>
          <DashboardPeriodPicker
            :year="draft.period.year"
            :month="draft.period.month"
            :loading="store.loading"
            @change-period="changePeriod"
          />
        </article>

        <UAlert
          v-if="draft && draft.period.unclassified_retention_lines > 0"
          color="warning"
          variant="soft"
          icon="i-lucide-triangle-alert"
          title="Hay retenciones pendientes de clasificar"
          :description="`${draft.period.unclassified_retention_lines} líneas sin código se excluyen del borrador. Revísalas en la bandeja de comprobantes emitidos.`"
        />

        <div
          v-if="draft"
          class="overflow-x-auto rounded-lg border border-default"
        >
          <table class="w-full text-sm">
            <thead class="bg-elevated/50">
              <tr>
                <th class="px-3 py-2 text-left">
                  Tipo
                </th>
                <th class="px-3 py-2 text-left">
                  Código de retención
                </th>
                <th class="px-3 py-2 text-right">
                  Base
                </th>
                <th class="px-3 py-2 text-right">
                  Retenido
                </th>
                <th class="px-3 py-2 text-right">
                  Comprobantes
                </th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(line, index) in store.lines"
                :key="index"
                class="border-t border-default"
              >
                <td class="px-3 py-2">
                  {{ line.tax_type }}
                </td>
                <td class="px-3 py-2 font-mono">
                  {{ line.retention_code }}
                </td>
                <td class="px-3 py-2 text-right">
                  {{ formatCents(line.base_cents) }}
                </td>
                <td class="px-3 py-2 text-right">
                  {{ formatCents(line.retained_cents) }}
                </td>
                <td class="px-3 py-2 text-right">
                  {{ line.documents_count }}
                </td>
              </tr>
              <tr v-if="store.lines.length === 0">
                <td
                  colspan="5"
                  class="px-3 py-4 text-center text-muted"
                >
                  Sin retenciones en el período.
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
    </AppPage>
  </AppShell>
</template>
