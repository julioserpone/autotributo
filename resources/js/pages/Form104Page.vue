<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { DropdownMenuItem } from '@nuxt/ui';

import AppShell from '@/layouts/AppShell.vue';
import AppPage from '@/components/layout/AppPage.vue';
import CompanyRequiredEmptyState from '@/components/companies/CompanyRequiredEmptyState.vue';
import DashboardPeriodPicker from '@/components/dashboard/DashboardPeriodPicker.vue';
import Form104OfficialGrid from '@/components/form104/Form104OfficialGrid.vue';
import Form104CoveragePanel from '@/components/form104/Form104CoveragePanel.vue';
import { useCompanyStore } from '@/stores/company';
import { useForm104Store, type DeclarationTransition, type Form104Line } from '@/stores/form104';
import { formatCents, periodLabel, periodStatusColor, periodStatusLabel } from '@/lib/dashboard';
import { declarationStatusLabel, form104Kpis } from '@/lib/form104';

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
const route = useRoute();
const router = useRouter();

const emptyStateReady = computed(
    () => companyStore.loaded && !companyStore.loading && !companyStore.hasCompany,
);

const draft = computed(() => store.draft);
const currentDate = new Date();
const currentYear = currentDate.getFullYear();
const currentMonth = currentDate.getMonth() + 1;
const periodTitle = computed(() => periodLabel(store.year, store.month));
const statusLabel = computed(() => periodStatusLabel(draft.value?.period.status ?? null));
const statusColor = computed(() => periodStatusColor(draft.value?.period.status ?? null));
const kpis = computed(() => (draft.value === null ? null : form104Kpis(draft.value)));
const aggregationFailed = computed(() => draft.value?.period.aggregation_status === 'failed');

/**
 * Aviso de naturaleza IVA incompleta o descuadrada contra la cabecera
 * (F5-09c). Los casilleros dependientes no se presentan como cifras finales.
 */
const ivaNatureAlert = computed<{ color: 'warning' | 'error'; title: string; description: string } | null>(() => {
    const nature = draft.value?.iva_nature;

    if (!nature) {
        return null;
    }

    if (nature.pending > 0) {
        return {
            color: 'warning',
            title: 'Naturaleza IVA pendiente por confirmar',
            description: `${nature.pending} de ${nature.items_total} líneas no tienen naturaleza IVA confirmada. Los casilleros 402/404/406/407/408/431/500/501/502/507/508/520/521/522/531/532 permanecen sin fuente o marcados como incompletos hasta revisarlas en cada comprobante; el código de tarifa no la determina.`,
        };
    }

    if (nature.complete && nature.reconciliation.balanced === false) {
        const sales = nature.reconciliation.sales;
        const purchases = nature.reconciliation.purchases;
        const differences: string[] = [];

        if (sales) {
            differences.push(`ventas: base ${formatCents(sales.diff_base_cents)}, IVA ${formatCents(sales.diff_tax_cents)}`);
        }

        if (purchases) {
            differences.push(`compras: base ${formatCents(purchases.diff_base_cents)}, IVA ${formatCents(purchases.diff_tax_cents)}`);
        }

        return {
            color: 'error',
            title: 'La naturaleza IVA no concilia con los agregados de cabecera',
            description: `Diferencia entre lo confirmado por línea y la cabecera de los comprobantes (${differences.join('; ')}). Revise las líneas o recalcule los agregados antes de usar los casilleros por naturaleza.`,
        };
    }

    return null;
});

/**
 * Acciones secundarias del formulario.
 *
 * La barra solo deja a la vista lo que se usa a diario («Declaraciones» y
 * «Guardar borrador»); recalcular y revisar hallazgos viven en este menú para
 * que la barra no se desborde en móvil.
 */
const secondaryActions = computed<DropdownMenuItem[][]>(() => [
    [
        {
            label: 'Recalcular agregados',
            icon: 'i-lucide-refresh-cw',
            loading: store.loading || store.recomputing,
            disabled: !companyStore.hasCompany,
            onSelect: () => {
                void recompute();
            },
        },
        {
            label: 'Revisar hallazgos',
            icon: 'i-lucide-shield-alert',
            disabled: !companyStore.hasCompany,
            to: { name: 'fiscal-findings' },
        },
    ],
]);

const declaration = computed(() => store.declaration);
/** Una declaración fuera de borrador no se regenera sin motivo (F5-05). */
const requiresReason = computed(
    () => declaration.value !== null && declaration.value.status !== 'draft',
);
const changeReason = ref('');
const filedReference = ref('');

const declarationColor = computed((): 'primary' | 'success' | 'info' | 'warning' | 'neutral' => {
    switch (declaration.value?.status) {
        case 'approved':
            return 'success';
        case 'filed':
            return 'primary';
        case 'in_review':
            return 'warning';
        case 'superseded':
            return 'neutral';
        default:
            return 'info';
    }
});

async function refresh(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        store.reset();

        return;
    }

    await store.fetchDraft(companyId);
    await store.fetchDeclaration(companyId);
    await store.fetchCoverage(companyId);

    if (store.declaration) {
        await store.fetchCoverage(companyId, store.declaration.id);
    }
}

/**
 * F5-02/F5-05: guarda el borrador como declaración versionada.
 *
 * El backend exige un período con agregados completos; si la última versión
 * ya está cerrada, pide el motivo y genera la versión siguiente.
 */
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
    }
}

/**
 * F5-05: mueve la declaración por su ciclo de vida.
 */
async function move(action: DeclarationTransition): Promise<void> {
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
        await store.fetchCoverage(companyId);

        if (store.declaration) {
            await store.fetchCoverage(companyId, store.declaration.id);
        }
    }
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
        await store.fetchCoverage(companyId);
    }
}

function changePeriod(payload: { year: number; month: number }): void {
    store.setPeriod(payload.year, payload.month);

    // La periodicidad del período cambia si el usuario salta de un período
    // mensual a un semestral/anual: se conserva la del store para que el
    // siguiente fetch use el mismo tipo de período.
    void router.replace({
        name: route.name,
        query: {
            ...route.query,
            year: String(payload.year),
            month: String(payload.month),
        },
    });
}

/**
 * Overrides del contador: confirmar o retirar la cifra de un casillero.
 *
 * El valor se escribe en dólares y se envía en centavos. El motivo es
 * obligatorio en el backend; aquí se valida antes para no viajar en vano.
 * El grid ya entrega la cifra numérica aprobada en `value_cents`; solo se pide
 * el motivo para dejarla auditada.
 */
const overrideLine = ref<Form104Line | null>(null);
const overrideValue = ref('');
const overrideReason = ref('');
const overrideError = ref('');

const overrideValueCents = computed((): number | null => {
    const normalized = overrideValue.value.trim().replace(',', '.');

    if (normalized === '' || ! /^-?\d+(\.\d{1,2})?$/.test(normalized)) {
        return null;
    }

    return Math.round(Number(normalized) * 100);
});

const canConfirmOverride = computed(
    () => overrideValueCents.value !== null && overrideReason.value.trim() !== '',
);

function openOverride(line: Form104Line): void {
    overrideLine.value = line;
    overrideValue.value = line.value_cents === null ? '' : (line.value_cents / 100).toFixed(2);
    overrideReason.value = line.override_reason ?? '';
    overrideError.value = '';
}

function closeOverride(): void {
    overrideLine.value = null;
    overrideValue.value = '';
    overrideReason.value = '';
    overrideError.value = '';
}

async function confirmOverride(): Promise<void> {
    const companyId = companyStore.activeCompany?.id;
    const line = overrideLine.value;
    const cents = overrideValueCents.value;

    if (companyId === undefined || companyId === null || line === null || cents === null) {
        return;
    }

    if (overrideReason.value.trim() === '') {
        overrideError.value = 'Indica el motivo: una cifra fiscal confirmada debe poder auditarse.';

        return;
    }

    const ok = await store.saveOverride(companyId, line.field, cents, overrideReason.value.trim());

    if (ok) {
        closeOverride();
    }
}

async function clearOverride(line: Form104Line): Promise<void> {
    const companyId = companyStore.activeCompany?.id;

    if (companyId === undefined || companyId === null) {
        return;
    }

    await store.deleteOverride(companyId, line.field);
}

/**
 * Resumen de empresa y período (F5-05).
 *
 * Se acopla bajo la cabecera de la página cuando el scroll lo alcanza: allí
 * pierde los márgenes laterales y el redondeo, y pega con el contenedor; al
 * volver arriba recupera su tarjeta gris original.
 */
const summary = ref<HTMLElement | null>(null);
const pinned = ref(false);
let scrollContainer: HTMLElement | null = null;
let scrollTarget: HTMLElement | Window | null = null;
/** Posición del bloque dentro del contenido desplazable, con el scroll arriba. */
let restTop = 0;
let frame = 0;

function findScrollContainer(element: HTMLElement | null): HTMLElement | null {
    let node = element?.parentElement ?? null;

    while (node !== null) {
        const overflow = getComputedStyle(node).overflowY;

        if (overflow === 'auto' || overflow === 'scroll') {
            return node;
        }

        node = node.parentElement;
    }

    return null;
}

function updatePinned(): void {
    const element = summary.value;

    if (element === null) {
        pinned.value = false;

        return;
    }

    if (scrollContainer === null) {
        pinned.value = element.getBoundingClientRect().top <= 1;

        return;
    }

    if (scrollContainer.scrollTop <= 0) {
        pinned.value = false;
        restTop = Math.max(
            0,
            element.getBoundingClientRect().top - scrollContainer.getBoundingClientRect().top,
        );

        return;
    }

    // Acoplado cuando el scroll ya recorrió el espacio que había sobre el bloque.
    pinned.value = scrollContainer.scrollTop >= restTop - 1;
}

function onScroll(): void {
    if (frame !== 0) {
        return;
    }

    frame = requestAnimationFrame(() => {
        frame = 0;
        updatePinned();
    });
}

function bindScrollListener(): void {
    scrollTarget?.removeEventListener('scroll', onScroll);
    scrollContainer = findScrollContainer(summary.value);
    scrollTarget = scrollContainer ?? window;
    scrollTarget.addEventListener('scroll', onScroll, { passive: true });
    updatePinned();
}

watch(summary, () => bindScrollListener());

onMounted(async () => {
    window.addEventListener('resize', onScroll, { passive: true });

    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    await refresh();
    bindScrollListener();
});

onBeforeUnmount(() => {
    window.removeEventListener('resize', onScroll);
    scrollTarget?.removeEventListener('scroll', onScroll);

    if (frame !== 0) {
        cancelAnimationFrame(frame);
    }
});

watch(
    () => [companyStore.activeCompany?.id, store.year, store.month, store.periodKind],
    () => {
        void refresh();
    },
);

function applyQueryPeriod(): void {
    // La vista de datos también se abre desde el asistente con el período y la
    // periodicidad ya elegidos; sin query conserva el período actual.
    const queryYear = Number(route.query.year);
    const queryMonth = Number(route.query.month);
    const queryKind = route.query.period_kind;

    if (Number.isInteger(queryYear) && queryYear > 0
        && Number.isInteger(queryMonth) && queryMonth >= 1 && queryMonth <= 12) {
        store.setPeriod(
            queryYear,
            queryMonth,
            queryKind === 'semestral' || queryKind === 'annual'
                ? queryKind
                : (companyStore.activeCompany?.iva_periodicity ?? 'monthly'),
        );
    }
}

watch(() => route.query, () => {
    applyQueryPeriod();
});

onMounted(async () => {
    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    applyQueryPeriod();
    await refresh();
});
</script>

<template>
  <AppShell>
    <AppPage
      title="Formulario 104"
    >
      <!-- Acciones bajo el encabezado: la barra queda fija y deja libre el
           título en pantallas pequeñas. -->
      <template #toolbar>
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-list-checks"
          label="Declaraciones"
          class="h-8 shrink-0"
          :to="{ name: 'form-104' }"
        />
        <UButton
          color="primary"
          variant="soft"
          size="sm"
          icon="i-lucide-save"
          :label="requiresReason ? 'Guardar nueva versión' : 'Guardar borrador'"
          class="h-8 shrink-0"
          :loading="store.saving"
          :disabled="!companyStore.hasCompany || !draft?.period.has_period || draft?.period.aggregation_status !== 'completed'"
          @click="saveDraft"
        />
        <UDropdownMenu
          :items="secondaryActions"
          :content="{ align: 'end', collisionPadding: 12 }"
        >
          <UButton
            color="neutral"
            variant="outline"
            size="sm"
            icon="i-lucide-ellipsis"
            label="Acciones"
            class="h-8 shrink-0"
            :loading="store.loading || store.recomputing"
            :disabled="!companyStore.hasCompany"
          />
        </UDropdownMenu>
      </template>

      <CompanyRequiredEmptyState
        v-if="emptyStateReady"
        description="Sin empresas no hay comprobantes que consolidar en el 104."
      />

      <template v-else>
        <article
          v-if="draft"
          ref="summary"
          class="relative sticky top-0 z-20 flex flex-wrap items-center justify-between gap-3 border border-default px-4 py-3 transition-all duration-200 ease-out"
          :class="pinned
            ? '-mx-4 -translate-y-4 border-x-0 border-t-0 bg-elevated shadow-sm sm:-mx-6 sm:-translate-y-6'
            : 'rounded-lg bg-elevated/50'"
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
              <p
                class="font-mono text-2xs text-muted"
                :title="draft.period.ruleset"
              >
                {{ draft.period.ruleset_label }}
              </p>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-3 text-xs text-muted">
            <DashboardPeriodPicker
              :year="draft.period.year"
              :month="draft.period.month"
              :loading="store.loading"
              :max-year="currentYear"
              :max-month="currentMonth"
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

          <div
            v-if="pinned"
            class="pointer-events-none absolute inset-x-0 top-full h-6 bg-gradient-to-b from-elevated to-transparent"
          />
        </article>


        <p class="text-sm text-muted">
          {{ periodTitle }} · IVA del período con los casilleros del formulario oficial del SRI.
        </p>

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
          v-if="ivaNatureAlert"
          :color="ivaNatureAlert.color"
          variant="soft"
          icon="i-lucide-scale"
          :title="ivaNatureAlert.title"
          :description="ivaNatureAlert.description"
        />

        <UAlert
          v-if="store.saveError"
          color="error"
          variant="soft"
          icon="i-lucide-triangle-alert"
          title="No se pudo guardar el borrador"
          :description="store.saveError"
        />

        <Form104CoveragePanel
          :coverage="store.coverage"
          :loading="store.coverageLoading"
          :error="store.coverageError"
          title="Diagnóstico de cobertura del borrador"
          @retry="refresh"
        />

        <Form104CoveragePanel
          v-if="store.declaration"
          :coverage="store.declarationCoverage"
          :loading="store.coverageLoading"
          :error="store.coverageError"
          :title="`Cobertura de la declaración guardada · versión ${store.declaration.version}`"
          @retry="refresh"
        />

        <UAlert
          v-if="store.declaration"
          color="success"
          variant="soft"
          icon="i-lucide-save"
          :title="`Declaración guardada · versión ${store.declaration.version}`"
          :description="`Estado ${declarationStatusLabel(store.declaration.status)}. Guardado el ${new Date(store.declaration.updated_at ?? store.declaration.created_at ?? '').toLocaleString('es-EC')}. Regenerarlo actualiza esta misma versión.`"
        />

        <section
          v-if="declaration"
          class="rounded-lg border border-default bg-elevated/50 p-4"
        >
          <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
              <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-medium text-highlighted">
                  Ciclo de vida de la declaración
                </h2>
                <UBadge
                  :color="declarationColor"
                  variant="subtle"
                  size="sm"
                >
                  {{ declaration.status_label }}
                </UBadge>
                <span class="text-2xs text-muted">Versión {{ declaration.version }}</span>
              </div>
              <p
                v-if="declaration.checksum"
                class="mt-1 font-mono text-2xs text-dimmed"
              >
                Huella {{ declaration.checksum.slice(0, 16) }}…
              </p>
              <p
                v-if="declaration.status === 'filed' && declaration.filed_at"
                class="mt-1 text-xs text-muted"
              >
                Presentada el {{ new Date(declaration.filed_at).toLocaleString('es-EC') }}
                <template v-if="declaration.filed_reference">
                  · referencia {{ declaration.filed_reference }}
                </template>
              </p>
              <p
                v-else-if="declaration.status === 'approved' && declaration.approved_at"
                class="mt-1 text-xs text-muted"
              >
                Aprobada el {{ new Date(declaration.approved_at).toLocaleString('es-EC') }}. Su contenido ya no se
                puede modificar: un cambio genera una versión nueva.
              </p>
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
              <UBadge
                v-else-if="declaration.status === 'superseded'"
                color="neutral"
                variant="subtle"
                size="sm"
              >
                Reemplazada por una versión posterior
              </UBadge>
            </div>
          </div>

          <div
            v-if="declaration.status !== 'draft'"
            class="mt-4 grid gap-3 sm:grid-cols-2"
          >
            <UFormField
              label="Motivo del cambio"
              help="Obligatorio al generar una versión nueva o al solicitar cambios."
            >
              <UInput
                v-model="changeReason"
                class="w-full"
                placeholder="Ej.: se corrigió una retención del período"
                maxlength="500"
              />
            </UFormField>
            <UFormField
              v-if="declaration.status === 'approved'"
              label="Referencia de la presentación"
              help="Número de declaración o comprobante del SRI."
            >
              <UInput
                v-model="filedReference"
                class="w-full"
                placeholder="Ej.: 104-2026-09-000123"
                maxlength="120"
              />
            </UFormField>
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

          <ol
            v-if="declaration.history.length > 0"
            class="mt-4 space-y-2 border-t border-default pt-3"
          >
            <li
              v-for="(event, index) in declaration.history"
              :key="`${event.to_status}-${index}`"
              class="flex flex-wrap items-baseline gap-x-2 text-xs text-muted"
            >
              <span class="font-medium text-highlighted">
                {{ event.to_status === 'draft' && event.from_status !== null ? 'Devuelta a borrador' : declarationStatusLabel(event.to_status) }}
              </span>
              <span v-if="event.from_status">
                ({{ declarationStatusLabel(event.from_status) }} → {{ declarationStatusLabel(event.to_status) }})
              </span>
              <span v-if="event.user_name">· {{ event.user_name }}</span>
              <span v-if="event.created_at">· {{ new Date(event.created_at).toLocaleString('es-EC') }}</span>
              <span
                v-if="event.reason"
                class="basis-full text-dimmed"
              >{{ event.reason }}</span>
            </li>
          </ol>
        </section>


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

        <Form104OfficialGrid
          v-if="draft"
          :layout="store.layout"
          :lines="store.lines"
          :loading="store.loading"
          :editable="draft.status.editable === true"
          @override="openOverride"
          @clear-override="clearOverride"
        />
      </template>
    </AppPage>

    <UModal
      :open="overrideLine !== null"
      :title="overrideLine === null ? 'Confirmar casillero' : `Confirmar el casillero ${overrideLine.field}`"
      @update:open="(open: boolean) => { if (!open) closeOverride(); }"
    >
      <template #body>
        <div
          v-if="overrideLine"
          class="space-y-4"
        >
          <p class="text-xs text-muted">
            {{ overrideLine.label }}
          </p>

          <UFormField
            label="Cifra a declarar (USD)"
            help="Reemplaza el cálculo automático para este período."
          >
            <UInput
              v-model="overrideValue"
              class="w-full"
              inputmode="decimal"
              placeholder="0.00"
            />
          </UFormField>

          <UFormField
            label="Motivo (obligatorio)"
            help="Queda en la declaración y en la traza de auditoría."
          >
            <UTextarea
              v-model="overrideReason"
              :rows="3"
              class="w-full"
              maxlength="500"
              placeholder="Ej.: arrastre confirmado con la declaración del mes anterior"
            />
          </UFormField>

          <p
            v-if="overrideError || store.error"
            class="text-xs text-error"
          >
            {{ overrideError || store.error }}
          </p>
        </div>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton
            color="neutral"
            variant="outline"
            size="sm"
            label="Cancelar"
            @click="closeOverride"
          />
          <UButton
            color="primary"
            variant="solid"
            size="sm"
            :loading="store.savingOverride !== null"
            :disabled="!canConfirmOverride"
            label="Confirmar cifra"
            @click="confirmOverride"
          />
        </div>
      </template>
    </UModal>
  </AppShell>
</template>
