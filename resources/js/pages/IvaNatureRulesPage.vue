<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';

import { ApiError } from '@/lib/api';
import { ivaNatureOptions, type IvaDirection } from '@/lib/ivaNature';
import AppPage from '@/components/layout/AppPage.vue';
import AppShell from '@/layouts/AppShell.vue';
import IvaNatureRulePatternHelpModal from '@/components/fiscal-documents/IvaNatureRulePatternHelpModal.vue';
import { useAuthStore } from '@/stores/auth';
import {
    useIvaNatureRulesStore,
    type IvaNatureMatchType,
    type IvaNatureRuleApi,
} from '@/stores/ivaNatureRules';

const authStore = useAuthStore();
const store = useIvaNatureRulesStore();

const canManageRules = computed(() => {
    const role = authStore.user?.memberships?.[0]?.role ?? '';

    return role === 'owner' || role === 'accountant';
});

const directionFilter = ref<'all' | IvaDirection>('all');
const directionFilterOptions = [
    { label: 'Todas las direcciones', value: 'all' },
    { label: 'Compras', value: 'purchases' },
    { label: 'Ventas', value: 'sales' },
];

const directionOptions = [
    { label: 'Compras', value: 'purchases' },
    { label: 'Ventas', value: 'sales' },
];

const matchTypeOptions = [
    { label: 'Código principal del ítem', value: 'main_code' },
    { label: 'Descripción exacta normalizada', value: 'description' },
];

const form = reactive<{
    direction: IvaDirection;
    match_type: IvaNatureMatchType;
    pattern: string;
    iva_nature: string;
    apply_pending: boolean;
}>({
    direction: 'purchases',
    match_type: 'main_code',
    pattern: '',
    iva_nature: '',
    apply_pending: true,
});

const natureOptions = computed(() => ivaNatureOptions(form.direction));

watch(
    () => form.direction,
    () => {
        if (!natureOptions.value.some((option) => option.value === form.iva_nature)) {
            form.iva_nature = '';
        }
    },
);

const saving = ref(false);
const busyRuleId = ref<number | null>(null);
const actionError = ref<string | null>(null);
const actionNotice = ref<string | null>(null);
const formErrors = ref<Record<string, string>>({});
const patternHelpOpen = ref(false);

function directionLabel(direction: string): string {
    if (direction === 'sales') return 'Ventas';
    if (direction === 'purchases') return 'Compras';

    return direction;
}

function errorMessage(caught: unknown, fallback: string): string {
    if (caught instanceof ApiError) {
        const firstFieldError = Object.values(caught.errors).flat()[0];

        return firstFieldError ?? caught.message;
    }

    return caught instanceof Error ? caught.message : fallback;
}

async function reload(): Promise<void> {
    await store.fetchRules(directionFilter.value);
}

function validateForm(): boolean {
    const errors: Record<string, string> = {};

    if (form.pattern.trim() === '') {
        errors.pattern = 'El patrón de la regla no puede estar vacío.';
    }

    if (form.iva_nature === '') {
        errors.iva_nature = 'Selecciona la naturaleza IVA que asignará la regla.';
    }

    formErrors.value = errors;

    return Object.keys(errors).length === 0;
}

async function submitRule(): Promise<void> {
    actionError.value = null;
    actionNotice.value = null;

    if (!validateForm()) {
        return;
    }

    saving.value = true;

    try {
        const response = await store.saveRule({
            direction: form.direction,
            match_type: form.match_type,
            pattern: form.pattern,
            iva_nature: form.iva_nature,
            apply_pending: form.apply_pending,
        });

        const created = response.meta?.created === true;
        const applied = response.meta?.applied ?? 0;
        const skipped = response.meta?.skipped_locked ?? 0;

        actionNotice.value = `Regla ${created ? 'creada' : 'actualizada'} (${form.match_type === 'main_code' ? 'código' : 'descripción'}: ${response.data.pattern}). ${
            form.apply_pending
                ? `${applied} ${applied === 1 ? 'línea pendiente actualizada' : 'líneas pendientes actualizadas'}${skipped > 0 ? `; ${skipped} omitidas en períodos cerrados` : ''}.`
                : 'No se aplicó a líneas existentes.'
        }`;

        form.pattern = '';
        formErrors.value = {};
        await reload();
    } catch (caught: unknown) {
        if (caught instanceof ApiError && Object.keys(caught.errors).length > 0) {
            formErrors.value = Object.fromEntries(
                Object.entries(caught.errors).map(([field, messages]) => [field, messages[0] ?? 'Valor inválido.']),
            );
        }

        actionError.value = errorMessage(caught, 'No se pudo guardar la regla de naturaleza IVA.');
    } finally {
        saving.value = false;
    }
}

async function applyRule(rule: IvaNatureRuleApi): Promise<void> {
    busyRuleId.value = rule.id;
    actionError.value = null;
    actionNotice.value = null;

    try {
        const result = await store.applyRule(rule.id);
        actionNotice.value = `Regla sobre ${rule.pattern} aplicada a ${result.applied} líneas pendientes en ${result.documents} comprobantes${
            result.skipped_locked > 0 ? `; ${result.skipped_locked} omitidas en períodos cerrados` : ''
        }.`;
        await reload();
    } catch (caught: unknown) {
        actionError.value = errorMessage(caught, 'No se pudo aplicar la regla.');
    } finally {
        busyRuleId.value = null;
    }
}

async function removeRule(rule: IvaNatureRuleApi): Promise<void> {
    busyRuleId.value = rule.id;
    actionError.value = null;
    actionNotice.value = null;

    try {
        await store.deleteRule(rule.id);
        actionNotice.value = `Regla sobre ${rule.pattern} eliminada. Las líneas ya confirmadas conservan su naturaleza.`;
        await reload();
    } catch (caught: unknown) {
        actionError.value = errorMessage(caught, 'No se pudo eliminar la regla.');
    } finally {
        busyRuleId.value = null;
    }
}

async function changeDirectionFilter(value: string): Promise<void> {
    directionFilter.value = value === 'sales' || value === 'purchases' ? value : 'all';
    await reload();
}

onMounted(() => {
    void reload();
});
</script>

<template>
  <AppShell>
    <AppPage
      title="Reglas de naturaleza IVA"
      description="Criterios explícitos del contador para asignar la naturaleza IVA de líneas futuras o pendientes en períodos abiertos."
    >
      <UAlert
        v-if="!canManageRules"
        color="info"
        variant="soft"
        icon="i-lucide-info"
        title="Solo lectura"
        description="Puedes consultar las reglas del estudio; crear, aplicar o eliminar requiere el permiso de administración de reglas."
      />

      <UAlert
        v-if="actionError"
        color="error"
        variant="soft"
        icon="i-lucide-alert-circle"
        :description="actionError"
      />

      <UAlert
        v-if="actionNotice"
        color="success"
        variant="soft"
        icon="i-lucide-check-circle-2"
        :description="actionNotice"
      />

      <section
        v-if="canManageRules"
        class="rounded-lg border border-default bg-elevated/50 p-4"
      >
        <h2 class="text-sm font-semibold text-highlighted">
          Nueva regla
        </h2>
        <p class="mt-0.5 text-xs text-muted">
          La regla se guarda en el estudio y solo afecta líneas pendientes; nunca pisa capturas manuales ni períodos cerrados.
        </p>

        <form
          class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5 lg:items-end"
          @submit.prevent="submitRule"
        >
          <UFormField
            label="Dirección"
            name="direction"
          >
            <USelect
              v-model="form.direction"
              :items="directionOptions"
              color="neutral"
              variant="outline"
              size="md"
              class="w-full"
            />
          </UFormField>

          <UFormField
            label="Coincidencia"
            name="match_type"
          >
            <USelect
              v-model="form.match_type"
              :items="matchTypeOptions"
              color="neutral"
              variant="outline"
              size="md"
              class="w-full"
            />
          </UFormField>

          <UFormField
            name="pattern"
            :error="formErrors.pattern ?? false"
          >
            <template #label>
              <span class="flex items-center gap-1">
                Patrón
                <UButton
                  type="button"
                  color="neutral"
                  variant="ghost"
                  size="xs"
                  icon="i-lucide-help-circle"
                  square
                  aria-label="Cómo usar el patrón"
                  title="Cómo usar el patrón"
                  @click.prevent.stop="patternHelpOpen = true"
                />
              </span>
            </template>
            <UInput
              v-model="form.pattern"
              :placeholder="form.match_type === 'main_code' ? 'Ej. COAD_001' : 'Ej. SERVICIO DE INTERNET'"
              color="neutral"
              variant="outline"
              size="md"
              class="w-full"
              maxlength="255"
            />
          </UFormField>

          <UFormField
            label="Naturaleza IVA destino"
            name="iva_nature"
            :error="formErrors.iva_nature ?? false"
          >
            <USelect
              v-model="form.iva_nature"
              :items="natureOptions"
              placeholder="Seleccionar…"
              color="neutral"
              variant="outline"
              size="md"
              class="w-full"
              :ui="{ content: 'z-50' }"
            />
          </UFormField>

          <div class="flex flex-col gap-2">
            <UCheckbox
              v-model="form.apply_pending"
              label="Aplicar a líneas pendientes abiertas"
            />
            <UButton
              type="submit"
              color="primary"
              variant="solid"
              size="md"
              icon="i-lucide-save"
              label="Guardar regla"
              :loading="saving"
              block
            />
          </div>
        </form>
      </section>

      <section class="overflow-hidden rounded-lg border border-default bg-elevated/50">
        <header class="flex flex-wrap items-center justify-between gap-2 border-b border-default p-4">
          <div>
            <h2 class="text-sm font-semibold text-highlighted">
              Reglas del estudio
            </h2>
            <p class="mt-0.5 text-xs text-muted">
              Solo se aplican a líneas pendientes de comprobantes compatibles con la dirección de la regla.
            </p>
          </div>

          <div class="w-full sm:w-56">
            <USelect
              :model-value="directionFilter"
              :items="directionFilterOptions"
              color="neutral"
              variant="outline"
              size="sm"
              class="w-full"
              :ui="{ content: 'z-50' }"
              @update:model-value="(value: string) => changeDirectionFilter(value)"
            />
          </div>
        </header>

        <div
          v-if="store.loading"
          class="space-y-2 p-4"
        >
          <div
            v-for="index in 3"
            :key="index"
            class="h-8 animate-pulse rounded bg-elevated"
          />
        </div>

        <UAlert
          v-else-if="store.error"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          :description="store.error"
          class="m-4"
        />

        <p
          v-else-if="store.rules.length === 0"
          class="px-4 py-8 text-center text-xs text-muted"
        >
          Aún no hay reglas de naturaleza IVA definidas.
        </p>

        <div
          v-else
          class="overflow-x-auto"
        >
          <table class="w-full text-left text-xs">
            <thead class="border-b border-default bg-elevated/60 text-2xs font-medium uppercase tracking-wider text-muted">
              <tr>
                <th class="px-4 py-2.5">
                  Dirección
                </th>
                <th class="px-4 py-2.5">
                  Coincidencia
                </th>
                <th class="px-4 py-2.5">
                  Patrón
                </th>
                <th class="px-4 py-2.5">
                  Naturaleza IVA
                </th>
                <th class="px-4 py-2.5">
                  Creada por
                </th>
                <th
                  v-if="canManageRules"
                  class="px-4 py-2.5 text-right"
                >
                  Acciones
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-default">
              <tr
                v-for="rule in store.rules"
                :key="rule.id"
                class="hover:bg-elevated/60"
              >
                <td class="px-4 py-3 font-medium text-highlighted">
                  {{ directionLabel(rule.direction) }}
                </td>
                <td class="px-4 py-3 text-muted">
                  {{ rule.match_type_label }}
                </td>
                <td class="px-4 py-3">
                  <code class="rounded bg-elevated px-1.5 py-0.5 font-mono text-2xs text-highlighted">{{ rule.pattern }}</code>
                </td>
                <td class="px-4 py-3 text-muted">
                  {{ rule.iva_nature_label }}
                </td>
                <td class="px-4 py-3 text-muted">
                  {{ rule.created_by?.name ?? '—' }}
                </td>
                <td
                  v-if="canManageRules"
                  class="px-4 py-3 text-right"
                >
                  <div class="inline-flex flex-wrap justify-end gap-1.5">
                    <UButton
                      color="primary"
                      variant="soft"
                      size="xs"
                      icon="i-lucide-play"
                      label="Aplicar a pendientes"
                      :loading="busyRuleId === rule.id"
                      :disabled="busyRuleId !== null"
                      @click="applyRule(rule)"
                    />
                    <UButton
                      color="error"
                      variant="ghost"
                      size="xs"
                      icon="i-lucide-trash-2"
                      label="Eliminar"
                      :disabled="busyRuleId !== null"
                      @click="removeRule(rule)"
                    />
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <IvaNatureRulePatternHelpModal v-model:open="patternHelpOpen" />
    </AppPage>
  </AppShell>
</template>
