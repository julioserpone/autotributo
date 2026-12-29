<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';

import { useRoute, useRouter } from 'vue-router';

import AppShell from '@/layouts/AppShell.vue';
import AppPage from '@/components/layout/AppPage.vue';
import CompanyRequiredEmptyState from '@/components/companies/CompanyRequiredEmptyState.vue';
import Form104OfficialGrid from '@/components/form104/Form104OfficialGrid.vue';
import { downloadFromUrl } from '@/lib/download';
import { useAuthStore } from '@/stores/auth';
import { useCompanyStore } from '@/stores/company';
import {
    useForm104Store,
    type DeclarationExportFormat,
} from '@/stores/form104';
import {
    declarationStatusColor,
    declarationStatusLabel,
    declarationStatusLabels,
    periodKindLabel,
} from '@/lib/form104';

/**
 * Vista de consulta de una declaración cerrada del Formulario 104.
 *
 * Las declaraciones aprobadas o presentadas no se editan ni se recorren con el
 * asistente. Aquí se muestra la foto guardada con la misma réplica del
 * formulario oficial que usa el paso 3 del asistente (F5-09b), pero en modo
 * lectura, para que se vea igual que el formulario del portal del SRI. Un
 * borrador sigue abriéndose en el asistente.
 */
const authStore = useAuthStore();
const companyStore = useCompanyStore();
const store = useForm104Store();
const route = useRoute();
const router = useRouter();

// Solo owner y accountant exportan (US-27); los demás roles consultan.
const canExport = computed(() => {
    const role = authStore.user?.memberships?.[0]?.role ?? '';

    return role === 'owner' || role === 'accountant';
});

const declaration = computed(() => store.declaration);
const draft = computed(() => declaration.value?.payload ?? null);
const period = computed(() => draft.value?.period ?? null);
const profile = computed(() => draft.value?.profile ?? null);
const lines = computed(() => draft.value?.lines ?? []);
const layout = computed(() => draft.value?.official_form.layout ?? []);

const emptyStateReady = computed(
    () => companyStore.loaded && !companyStore.loading && !companyStore.hasCompany,
);

const declarationId = computed<number | null>(() => {
    const raw = route.params.declarationId;

    if (typeof raw !== 'string' || raw === '') {
        return null;
    }

    const parsed = Number(raw);

    return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
});

const loading = ref(false);

function companyId(): string | null {
    return companyStore.activeCompany?.id ?? null;
}

async function loadDeclaration(): Promise<void> {
    const id = companyId();

    if (id === null) {
        store.reset();

        return;
    }

    const savedId = declarationId.value;

    if (savedId === null) {
        await router.replace({ name: 'form-104' });

        return;
    }

    loading.value = true;

    try {
        const saved = await store.fetchDeclarationById(id, savedId);

        if (saved === null) {
            return;
        }

        // Un borrador se edita y se consulta en el asistente; esta vista solo
        // cubre declaraciones cerradas.
        if (saved.status === 'draft') {
            await router.replace({
                name: 'form-104-declaration-edit',
                params: { declarationId: saved.id },
                query: { mode: 'view' },
            });
        }
    } finally {
        loading.value = false;
    }
}

function backToList(): void {
    void router.push({ name: 'form-104' });
}

function formatDate(value: string | null): string {
    return value === null ? '—' : new Date(value).toLocaleDateString('es-EC');
}

function isExporting(format: DeclarationExportFormat): boolean {
    return store.exportingKey === `${declaration.value?.id ?? 0}:${format}`;
}

async function exportDeclaration(format: DeclarationExportFormat): Promise<void> {
    const id = companyId();
    const current = declaration.value;

    if (id === null || current === null) {
        return;
    }

    const ready = await store.requestDeclarationExport(id, current.id, format);

    if (ready?.status === 'completed' && ready.download_url !== null) {
        downloadFromUrl(ready.download_url, ready.filename);
    }
}

onMounted(async () => {
    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    await loadDeclaration();
});

watch(
    () => companyStore.activeCompany?.id,
    () => {
        void loadDeclaration();
    },
);
</script>

<template>
  <AppShell>
    <AppPage
      title="Declaración del Formulario 104"
      :description="declaration
        ? `Foto guardada de la declaración: período ${declaration.period_label} · versión ${declaration.version}.`
        : 'Consulta la foto guardada de una declaración cerrada del 104.'"
    >
      <template #toolbar>
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-arrow-left"
          label="Declaraciones"
          class="h-8 shrink-0"
          @click="backToList"
        />
        <template v-if="declaration && canExport">
          <UButton
            color="neutral"
            variant="outline"
            size="sm"
            icon="i-lucide-file-down"
            label="PDF"
            title="Exportar PDF"
            class="h-8 shrink-0"
            :loading="isExporting('pdf')"
            :disabled="store.exportingKey !== null"
            @click="exportDeclaration('pdf')"
          />
          <UButton
            color="neutral"
            variant="outline"
            size="sm"
            icon="i-lucide-table-2"
            label="Excel"
            title="Exportar Excel"
            class="h-8 shrink-0"
            :loading="isExporting('xlsx')"
            :disabled="store.exportingKey !== null"
            @click="exportDeclaration('xlsx')"
          />
        </template>
      </template>

      <CompanyRequiredEmptyState
        v-if="emptyStateReady"
        description="Sin un contribuyente activo no hay declaraciones de IVA que consultar."
      />

      <template v-else>
        <UAlert
          v-if="store.exportError"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo exportar la declaración"
          :description="store.exportError"
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Cerrar"
              @click="store.clearExportError()"
            />
          </template>
        </UAlert>

        <UAlert
          v-if="store.declarationsError"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo cargar la declaración"
          :description="store.declarationsError"
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Reintentar"
              @click="loadDeclaration"
            />
          </template>
        </UAlert>

        <UAlert
          v-else-if="declaration"
          color="neutral"
          variant="soft"
          icon="i-lucide-lock"
          :title="`Declaración ${declarationStatusLabel(declaration.status)} · versión ${declaration.version}`"
          description="Esta declaración ya está cerrada: se muestra como quedó guardada y no se puede modificar. Para corregirla hay que generar una versión nueva."
        >
          <template #actions>
            <UBadge
              :color="declarationStatusColor(declaration.status)"
              variant="subtle"
              size="sm"
            >
              {{ declaration.status_label }}
            </UBadge>
          </template>
        </UAlert>

        <template v-if="declaration && draft">
          <!-- Cabecera del formulario oficial: período, RUC y estado -->
          <section
            class="rounded-lg border border-default bg-elevated/50 p-4"
            data-testid="declaration-readonly-header"
          >
            <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <div class="rounded-md border border-default bg-elevated/60 px-3 py-2">
                <dt class="text-2xs uppercase tracking-wider text-dimmed">
                  Contribuyente
                </dt>
                <dd class="mt-1 text-sm font-medium text-highlighted">
                  {{ draft.company.legal_name }}
                </dd>
                <dd class="mt-0.5 font-mono text-2xs text-muted">
                  RUC {{ draft.company.ruc }}
                </dd>
              </div>
              <div class="rounded-md border border-default bg-elevated/60 px-3 py-2">
                <dt class="text-2xs uppercase tracking-wider text-dimmed">
                  Período
                </dt>
                <dd class="mt-1 text-sm font-medium text-highlighted">
                  {{ declaration.period_label }}
                </dd>
                <dd class="mt-0.5 text-2xs text-muted">
                  {{ periodKindLabel(declaration.period_kind) }}
                  <span v-if="period"> · {{ period.from }} a {{ period.to }}</span>
                </dd>
              </div>
              <div class="rounded-md border border-default bg-elevated/60 px-3 py-2">
                <dt class="text-2xs uppercase tracking-wider text-dimmed">
                  Formulario
                </dt>
                <dd class="mt-1 text-sm font-medium text-highlighted">
                  Formulario 104
                </dd>
                <dd class="mt-0.5 text-2xs text-muted">
                  {{ period?.ruleset_label ?? draft.period.ruleset ?? '—' }}
                </dd>
              </div>
              <div class="rounded-md border border-default bg-elevated/60 px-3 py-2">
                <dt class="text-2xs uppercase tracking-wider text-dimmed">
                  Estado
                </dt>
                <dd class="mt-1 flex items-center gap-2 text-sm font-medium text-highlighted">
                  {{ declaration.status_label }}
                  <span class="text-2xs font-normal text-muted">· versión {{ declaration.version }}</span>
                </dd>
                <dd class="mt-0.5 text-2xs text-muted">
                  Aprobada: {{ formatDate(declaration.approved_at) }}
                  <span v-if="declaration.filed_at"> · Presentada: {{ formatDate(declaration.filed_at) }}</span>
                </dd>
              </div>
            </dl>
          </section>

          <!-- Casilleros: misma réplica del SRI que el paso 3 del asistente, en lectura -->
          <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 class="text-sm font-medium text-highlighted">
                  Formulario del 104
                </h2>
                <p class="mt-0.5 text-xs text-muted">
                  {{ declaration.period_label }} · casilleros que aplican al perfil del período.
                </p>
              </div>
              <UBadge
                :color="profile?.confirmed ? 'success' : 'warning'"
                variant="subtle"
                size="sm"
              >
                {{ profile?.confirmed ? 'Cuestionario confirmado' : 'Cuestionario pendiente' }}
              </UBadge>
            </div>

            <Form104OfficialGrid
              :layout="layout"
              :lines="lines"
              :loading="loading"
              :editable="false"
            />
          </section>

          <!-- Trazabilidad de la declaración guardada -->
          <section
            v-if="declaration.history.length > 0"
            class="rounded-lg border border-default bg-elevated/50 px-3 py-2 text-xs text-muted"
          >
            <p class="font-medium text-highlighted">
              Historial
            </p>
            <ul class="mt-1.5 space-y-1">
              <li
                v-for="(event, index) in declaration.history"
                :key="`${event.to_status}-${index}`"
                class="flex flex-wrap items-baseline gap-1.5"
              >
                <span
                  class="font-medium text-highlighted"
                >{{ declarationStatusLabels[event.to_status] ?? event.to_status }}</span>
                <span v-if="event.created_at">· {{ formatDate(event.created_at) }}</span>
                <span v-if="event.user_name">· {{ event.user_name }}</span>
                <span v-if="event.reason">· {{ event.reason }}</span>
              </li>
            </ul>
          </section>

          <div class="flex flex-wrap items-center justify-end gap-2">
            <UButton
              color="neutral"
              variant="outline"
              size="sm"
              icon="i-lucide-arrow-left"
              label="Volver a declaraciones"
              @click="backToList"
            />
          </div>
        </template>
      </template>
    </AppPage>
  </AppShell>
</template>