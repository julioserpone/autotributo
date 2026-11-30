<script setup lang="ts">
import { computed, onMounted, watch } from 'vue';

import AppShell from '@/layouts/AppShell.vue';
import AppPage from '@/components/layout/AppPage.vue';
import CompanyRequiredEmptyState from '@/components/companies/CompanyRequiredEmptyState.vue';
import DashboardPeriodPicker from '@/components/dashboard/DashboardPeriodPicker.vue';
import Form104SectionTable from '@/components/form104/Form104SectionTable.vue';
import { useCompanyStore } from '@/stores/company';
import { useForm104Store } from '@/stores/form104';
import { formatCents, periodLabel, periodStatusColor, periodStatusLabel } from '@/lib/dashboard';
import { form104Kpis, groupForm104Lines } from '@/lib/form104';

/**
 * Vista del Formulario 104 (F4-09).
 *
 * Muestra el formulario oficial completo —todos sus casilleros, en el orden
 * del XLS del SRI— con las cifras derivadas de los comprobantes del período,
 * el estado de cada campo y el drill-down a la bandeja. Es un **borrador**:
 * la declaración persistida, el arrastre de crédito y la exportación son de
 * F5-02/F5-05 y requieren la firma del contador.
 */
const companyStore = useCompanyStore();
const store = useForm104Store();

const emptyStateReady = computed(
    () => companyStore.loaded && !companyStore.loading && !companyStore.hasCompany,
);

const draft = computed(() => store.draft);
const periodTitle = computed(() => periodLabel(store.year, store.month));
const statusLabel = computed(() => periodStatusLabel(draft.value?.period.status ?? null));
const statusColor = computed(() => periodStatusColor(draft.value?.period.status ?? null));
const kpis = computed(() => (draft.value === null ? null : form104Kpis(draft.value)));
const groups = computed(() => groupForm104Lines(store.lines, store.sections));
const aggregationFailed = computed(() => draft.value?.period.aggregation_status === 'failed');

async function refresh(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        store.reset();

        return;
    }

    await store.fetchDraft(companyId);
    await store.fetchDeclaration(companyId);
}

/**
 * F5-02: guarda el borrador como declaración versionada.
 *
 * El backend exige un período con agregados completos; si no lo está, la
 * página muestra el motivo devuelto en `saveError`.
 */
async function saveDraft(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        return;
    }

    await store.saveDraft(companyId);
}

/**
 * F5-07d: recalcula los agregados y vuelve a leer el borrador.
 *
 * Necesario cuando el período quedó vacío por un fallo de agregación previo
 * (por ejemplo, tras una sincronización anterior al arreglo de F5-07).
 */
async function recompute(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        return;
    }

    const ok = await store.recompute(companyId);

    if (ok) {
        await store.fetchDraft(companyId);
    }
}

function changePeriod(payload: { year: number; month: number }): void {
    store.setPeriod(payload.year, payload.month);
}

watch(
    () => [companyStore.activeCompany?.id, store.year, store.month],
    () => {
        void refresh();
    },
);

onMounted(async () => {
    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    await refresh();
});
</script>

<template>
  <AppShell>
    <AppPage
      title="Formulario 104"
      :description="`${periodTitle} · IVA del período con los casilleros del formulario oficial del SRI.`"
    >
      <template #actions>
        <UButton
          color="primary"
          variant="soft"
          size="sm"
          icon="i-lucide-save"
          label="Guardar borrador"
          class="h-8"
          :loading="store.saving"
          :disabled="!companyStore.hasCompany || !draft?.period.has_period || draft?.period.aggregation_status !== 'completed'"
          @click="saveDraft"
        />
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-refresh-cw"
          label="Recalcular"
          class="h-8"
          :loading="store.loading || store.recomputing"
          :disabled="!companyStore.hasCompany"
          @click="recompute"
        />
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-shield-alert"
          label="Hallazgos"
          class="h-8"
          :disabled="!companyStore.hasCompany"
          :to="{ name: 'fiscal-findings' }"
        />
      </template>

      <CompanyRequiredEmptyState
        v-if="emptyStateReady"
        description="Sin empresas no hay comprobantes que consolidar en el 104."
      />

      <template v-else>
        <UAlert
          v-if="store.error"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo cargar el formulario"
          :description="store.error"
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Reintentar"
              @click="refresh"
            />
          </template>
        </UAlert>

        <UAlert
          v-if="draft"
          color="warning"
          variant="soft"
          icon="i-lucide-file-pen-line"
          title="Borrador, no una declaración"
          :description="draft.status.notice"
        />

        <UAlert
          v-if="store.saveError"
          color="error"
          variant="soft"
          icon="i-lucide-triangle-alert"
          title="No se pudo guardar el borrador"
          :description="store.saveError"
        />

        <UAlert
          v-if="store.declaration"
          color="success"
          variant="soft"
          icon="i-lucide-save"
          :title="`Borrador guardado · versión ${store.declaration.version}`"
          :description="`Estado ${store.declaration.status}. Guardado el ${new Date(store.declaration.updated_at ?? store.declaration.created_at ?? '').toLocaleString('es-EC')}. Regenerarlo actualiza esta misma versión.`"
        />

        <article
          v-if="draft"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-default bg-elevated/50 px-4 py-3"
        >
          <div class="flex items-center gap-3">
            <UIcon
              name="i-lucide-building-2"
              class="size-5 text-muted"
            />
            <div>
              <p class="text-sm font-medium text-highlighted">
                {{ draft.company.legal_name }}
              </p>
              <p class="font-mono text-2xs text-muted">
                RUC {{ draft.company.ruc }} · Formulario {{ draft.period.form_code }} ({{ draft.period.resolution }})
              </p>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-3 text-xs text-muted">
            <DashboardPeriodPicker
              :year="draft.period.year"
              :month="draft.period.month"
              :loading="store.loading"
              @change-period="changePeriod"
            />
            <UBadge
              :color="statusColor"
              variant="subtle"
              size="md"
              class="gap-1.5 font-medium"
            >
              <span class="size-1.5 rounded-full bg-current" />
              {{ statusLabel }}
            </UBadge>
          </div>
        </article>

        <p
          v-if="draft?.period.computed_at"
          class="text-xs text-muted"
        >
          Agregados calculados el {{ new Date(draft.period.computed_at).toLocaleString('es-EC') }}.
        </p>

        <div
          v-if="kpis"
          class="grid grid-cols-2 gap-3 lg:grid-cols-5"
        >
          <article class="rounded-lg border border-default bg-elevated/50 p-4">
            <p class="text-2xs uppercase tracking-wider text-dimmed">
              Ventas gravadas
            </p>
            <p class="mt-1 font-mono text-base font-semibold tabular-nums text-highlighted">
              {{ formatCents(kpis.gravadasBaseCents) }}
            </p>
            <p class="mt-0.5 text-2xs text-muted">
              Campo 401
            </p>
          </article>
          <article class="rounded-lg border border-default bg-elevated/50 p-4">
            <p class="text-2xs uppercase tracking-wider text-dimmed">
              IVA ventas
            </p>
            <p class="mt-1 font-mono text-base font-semibold tabular-nums text-highlighted">
              {{ formatCents(kpis.ivaVentasCents) }}
            </p>
            <p class="mt-0.5 text-2xs text-muted">
              Campo 429
            </p>
          </article>
          <article class="rounded-lg border border-default bg-elevated/50 p-4">
            <p class="text-2xs uppercase tracking-wider text-dimmed">
              IVA compras
            </p>
            <p class="mt-1 font-mono text-base font-semibold tabular-nums text-highlighted">
              {{ formatCents(kpis.ivaComprasCents) }}
            </p>
            <p class="mt-0.5 text-2xs text-muted">
              Campo 529
            </p>
          </article>
          <article class="rounded-lg border border-default bg-elevated/50 p-4">
            <p class="text-2xs uppercase tracking-wider text-dimmed">
              Crédito tributario
            </p>
            <p class="mt-1 font-mono text-base font-semibold tabular-nums text-highlighted">
              {{ formatCents(kpis.creditoCents) }}
            </p>
            <p class="mt-0.5 text-2xs text-muted">
              Campo 564
            </p>
          </article>
          <article class="rounded-lg border border-default bg-elevated/50 p-4">
            <p class="text-2xs uppercase tracking-wider text-dimmed">
              Retenciones IVA
            </p>
            <p class="mt-1 font-mono text-base font-semibold tabular-nums text-highlighted">
              {{ formatCents(kpis.retencionesIvaCents) }}
            </p>
            <p class="mt-0.5 text-2xs text-muted">
              Campo 799
            </p>
          </article>
        </div>

        <UAlert
          v-if="store.blockingFindings > 0"
          color="error"
          variant="soft"
          icon="i-lucide-triangle-alert"
          :title="`${store.blockingFindings} hallazgo(s) abierto(s) en el período`"
          description="Los comprobantes con totales inconsistentes, RUC inválido, empresa fantasma o secuencial duplicado bloquean el cierre de la declaración."
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Revisar hallazgos"
              :to="{ name: 'fiscal-findings' }"
            />
          </template>
        </UAlert>

        <UAlert
          v-if="aggregationFailed && draft"
          color="error"
          variant="soft"
          icon="i-lucide-database-zap"
          title="Los agregados de este período no se calcularon"
          :description="`${draft.period.aggregation_error ?? 'La agregación falló.'} Mientras no se recalculen, el formulario no puede mostrar cifras del período.`"
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Recalcular agregados"
              :loading="store.recomputing"
              @click="recompute"
            />
          </template>
        </UAlert>

        <UAlert
          v-if="draft && !draft.period.has_period && !store.loading"
          color="info"
          variant="soft"
          icon="i-lucide-info"
          title="Período sin comprobantes procesados"
          description="Sincroniza con el SRI o carga un XML autorizado; los agregados se calculan solos al cerrar la sincronización. Si ya sincronizaste, pulsa «Recalcular»."
        />

        <section
          v-if="draft && (draft.proportionality.sales_zero > 0 || draft.proportionality.sales_general > 0)"
          class="rounded-lg border border-default bg-elevated/50 p-4"
        >
          <h2 class="text-sm font-medium text-highlighted">
            Proporcionalidad de IVA
          </h2>
          <p class="mt-0.5 text-xs text-muted">
            El casillero 563 mide la proporción de ventas con derecho a crédito sobre el total. El borrador
            todavía no distingue las ventas 0 % con y sin derecho a crédito, por lo que el factor se deja
            vacío hasta la clasificación de naturaleza IVA (F5-09).
          </p>
          <dl class="mt-3 grid grid-cols-2 gap-3 text-xs sm:grid-cols-4">
            <div>
              <dt class="text-2xs uppercase tracking-wider text-dimmed">
                Ventas 0 %
              </dt>
              <dd class="mt-0.5 font-mono tabular-nums text-highlighted">
                {{ formatCents(draft.proportionality.sales_zero) }}
              </dd>
            </div>
            <div>
              <dt class="text-2xs uppercase tracking-wider text-dimmed">
                Ventas gravadas
              </dt>
              <dd class="mt-0.5 font-mono tabular-nums text-highlighted">
                {{ formatCents(draft.proportionality.sales_general) }}
              </dd>
            </div>
            <div>
              <dt class="text-2xs uppercase tracking-wider text-dimmed">
                Factor
              </dt>
              <dd class="mt-0.5 font-mono tabular-nums text-highlighted">
                {{ draft.proportionality.proportionality_factor ?? '—' }}
              </dd>
            </div>
            <div>
              <dt class="text-2xs uppercase tracking-wider text-dimmed">
                Crédito proporcional
              </dt>
              <dd class="mt-0.5 font-mono tabular-nums text-highlighted">
                {{ draft.proportionality.purchases_common_tax_to_credit === null
                  ? '—'
                  : formatCents(draft.proportionality.purchases_common_tax_to_credit) }}
              </dd>
            </div>
          </dl>
        </section>

        <div
          v-if="store.loading && draft === null"
          class="flex items-center justify-center py-12 text-muted"
          role="status"
          aria-live="polite"
        >
          Cargando el formulario…
        </div>

        <Form104SectionTable
          v-for="group in groups"
          v-else
          :key="group.key"
          :section="group"
          :loading="store.loading"
        />
      </template>
    </AppPage>
  </AppShell>
</template>
