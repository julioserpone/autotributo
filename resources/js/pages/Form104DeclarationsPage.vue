<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';

import { useRoute, useRouter } from 'vue-router';

import AppShell from '@/layouts/AppShell.vue';
import AppPage from '@/components/layout/AppPage.vue';
import CompanyRequiredEmptyState from '@/components/companies/CompanyRequiredEmptyState.vue';
import Form104DeclarationTable from '@/components/form104/Form104DeclarationTable.vue';
import { downloadFromUrl } from '@/lib/download';
import { useAuthStore } from '@/stores/auth';
import { useCompanyStore } from '@/stores/company';
import {
    useForm104Store,
    type DeclarationExportFormat,
    type Form104DeclarationSummary,
} from '@/stores/form104';

/**
 * Entrada del Formulario 104 (F5-09b).
 *
 * Muestra las declaraciones previas del contribuyente antes de abrir el
 * asistente. La tabla replica la bandeja de comprobantes: filtros por período,
 * tipo y estado, paginación y acciones por fila. Un borrador se puede editar
 * en el asistente; una declaración aprobada o presentada solo se consulta en
 * la vista de lectura del formulario.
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

const currentYear = new Date().getFullYear();
const applying = ref(false);

const emptyStateReady = computed(
    () => companyStore.loaded && !companyStore.loading && !companyStore.hasCompany,
);

const yearOptions = computed(() => [
    { label: 'Todos los años', value: 'all' },
    ...Array.from({ length: 8 }, (_, index) => {
        const year = currentYear - index;

        return { label: String(year), value: String(year) };
    }),
]);

const periodKindOptions = [
    { label: 'Todas las periodicidades', value: 'all' },
    { label: 'Mensual', value: 'monthly' },
    { label: 'Semestral', value: 'semestral' },
    { label: 'Anual', value: 'annual' },
];

const statusOptions = [
    { label: 'Todos los estados', value: 'all' },
    { label: 'Borrador', value: 'draft' },
    { label: 'En revisión', value: 'in_review' },
    { label: 'Aprobada', value: 'approved' },
    { label: 'Presentada', value: 'filed' },
    { label: 'Reemplazada', value: 'superseded' },
];

const yearValue = computed<string>({
    get: () => (store.declarationFilters.year === null ? 'all' : String(store.declarationFilters.year)),
    set: (value) => {
        store.declarationFilters.year = value === 'all' ? null : Number(value);
    },
});

const hasFilters = computed(
    () => store.declarationFilters.search.trim() !== ''
        || store.declarationFilters.year !== null
        || store.declarationFilters.periodKind !== 'all'
        || store.declarationFilters.status !== 'all',
);

const savedMessage = computed(() => {
    const saved = route.query.saved;

    if (saved === 'draft') {
        return 'Borrador guardado. Puedes retomarlo desde la tabla cuando quieras.';
    }

    if (saved === 'definitive') {
        return 'Declaración guardada como definitiva. El contenido quedó bloqueado.';
    }

    return null;
});

function companyId(): string | null {
    return companyStore.activeCompany?.id ?? null;
}

async function refresh(page = 1): Promise<void> {
    const id = companyId();

    if (id === null) {
        return;
    }

    await store.fetchDeclarations(id, page);
}

async function applyFilters(): Promise<void> {
    applying.value = true;

    try {
        await refresh(1);
    } finally {
        applying.value = false;
    }
}

async function clearFilters(): Promise<void> {
    store.resetDeclarationFilters();
    await refresh(1);
}

function dismissSavedMessage(): void {
    const query = { ...route.query };
    delete query.saved;
    void router.replace({ name: 'form-104', query });
}

function createDeclaration(): void {
    void router.push({ name: 'form-104-new' });
}

function viewDeclaration(declaration: Form104DeclarationSummary): void {
    // Una declaración cerrada se consulta con la réplica del formulario en
    // lectura; un borrador se abre en el asistente en modo consulta para no
    // perder el recorrido de los pasos.
    if (declaration.status === 'draft') {
        void router.push({
            name: 'form-104-declaration-edit',
            params: { declarationId: declaration.id },
            query: { mode: 'view' },
        });

        return;
    }

    void router.push({
        name: 'form-104-declaration-view',
        params: { declarationId: declaration.id },
    });
}

function editDeclaration(declaration: Form104DeclarationSummary): void {
    void router.push({
        name: 'form-104-declaration-edit',
        params: { declarationId: declaration.id },
    });
}

function changePage(page: number): void {
    void refresh(page);
}

async function exportDeclaration(
    declaration: Form104DeclarationSummary,
    format: DeclarationExportFormat,
): Promise<void> {
    const id = companyId();

    if (id === null) {
        return;
    }

    const ready = await store.requestDeclarationExport(id, declaration.id, format);

    if (ready?.status === 'completed' && ready.download_url !== null) {
        downloadFromUrl(ready.download_url, ready.filename);
    }
}

onMounted(async () => {
    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    await refresh();
});

watch(
    () => companyStore.activeCompany?.id,
    () => {
        void refresh(1);
    },
);
</script>

<template>
  <AppShell>
    <AppPage
      title="Formulario 104"
      description="Declaraciones de IVA del contribuyente: período, estado, versión y total a pagar."
    >
      <!-- Acciones bajo el encabezado: la barra queda fija y deja libre el
           título en pantallas pequeñas. -->
      <template #toolbar>
        <UButton
          color="neutral"
          variant="outline"
          icon="i-lucide-table-2"
          label="Formulario calculado"
          class="h-8 shrink-0"
          :to="{ name: 'form-104-data' }"
        />
        <UButton
          color="primary"
          icon="i-lucide-plus"
          label="Nueva declaración"
          class="h-8 shrink-0"
          @click="createDeclaration"
        />
      </template>

      <CompanyRequiredEmptyState
        v-if="emptyStateReady"
        description="Sin un contribuyente activo no hay declaraciones de IVA que consultar."
      />

      <template v-else>
        <UAlert
          v-if="savedMessage"
          color="success"
          variant="soft"
          icon="i-lucide-check-circle-2"
          title="Declaración guardada"
          :description="savedMessage"
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Cerrar"
              @click="dismissSavedMessage"
            />
          </template>
        </UAlert>

        <!-- Filtros, mismo patrón que la bandeja de comprobantes -->
        <section class="rounded-lg border border-default bg-elevated/50 p-4">
          <form
            class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-6"
            @submit.prevent="applyFilters"
          >
            <UFormField
              label="Buscar"
              name="search"
              class="lg:col-span-2"
            >
              <UInput
                v-model="store.declarationFilters.search"
                placeholder="Período, año o referencia…"
                icon="i-lucide-search"
                color="neutral"
                variant="outline"
                size="md"
                class="w-full"
              />
            </UFormField>

            <UFormField
              label="Año"
              name="year"
            >
              <USelect
                v-model="yearValue"
                :items="yearOptions"
                color="neutral"
                variant="outline"
                size="md"
                class="w-full"
              />
            </UFormField>

            <UFormField
              label="Periodicidad"
              name="period_kind"
            >
              <USelect
                v-model="store.declarationFilters.periodKind"
                :items="periodKindOptions"
                color="neutral"
                variant="outline"
                size="md"
                class="w-full"
              />
            </UFormField>

            <UFormField
              label="Estado"
              name="status"
            >
              <USelect
                v-model="store.declarationFilters.status"
                :items="statusOptions"
                color="neutral"
                variant="outline"
                size="md"
                class="w-full"
              />
            </UFormField>

            <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-1">
              <UButton
                type="submit"
                color="primary"
                icon="i-lucide-filter"
                label="Filtrar"
                block
                :loading="applying"
              />
              <UButton
                v-if="hasFilters"
                color="neutral"
                variant="outline"
                icon="i-lucide-x"
                label="Limpiar"
                @click="clearFilters"
              />
            </div>
          </form>
        </section>

        <UAlert
          v-if="store.declarationsError"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudieron cargar las declaraciones"
          :description="store.declarationsError"
        >
          <template #actions>
            <UButton
              color="neutral"
              variant="outline"
              size="xs"
              label="Reintentar"
              @click="refresh()"
            />
          </template>
        </UAlert>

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

        <Form104DeclarationTable
          :declarations="store.declarations"
          :meta="store.declarationsMeta"
          :loading="store.declarationsLoading"
          :has-filters="hasFilters"
          :can-export="canExport"
          :exporting-key="store.exportingKey"
          @view="viewDeclaration"
          @edit="editDeclaration"
          @export="exportDeclaration"
          @page="changePage"
        />
      </template>
    </AppPage>
  </AppShell>
</template>
