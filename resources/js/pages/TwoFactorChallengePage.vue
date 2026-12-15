<script setup lang="ts">
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import AuthLayout from '@/layouts/AuthLayout.vue';
import { postJson } from '@/lib/api';

const route = useRoute();
const router = useRouter();

/** Ruta interna a la que volver tras verificar (el módulo previo). */
function redirectTarget(): string | { name: 'dashboard' } {
    const value = route.query.redirect;

    return typeof value === 'string' && value.startsWith('/') ? value : { name: 'dashboard' };
}

const code = ref('');
const recoveryCode = ref('');
const useRecovery = ref(false);
const submitting = ref(false);
const error = ref<string | null>(null);

async function submit(): Promise<void> {
    if (submitting.value) {
        return;
    }

    submitting.value = true;
    error.value = null;

    try {
        await postJson('/api/v1/auth/two-factor/challenge', useRecovery.value
            ? { recovery_code: recoveryCode.value }
            : { code: code.value });
        await router.push(redirectTarget());
    } catch (caught: unknown) {
        error.value = caught instanceof Error ? caught.message : 'No se pudo verificar el código.';
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
  <AuthLayout
    title="Verificación en dos pasos"
    subtitle="Ingresa el código de tu aplicación de autenticación."
  >
    <form
      class="space-y-4"
      @submit.prevent="submit"
    >
      <template v-if="!useRecovery">
        <UFormField
          label="Código"
          name="code"
        >
          <UInput
            id="code"
            v-model="code"
            class="w-full bg-elevated/40"
            type="text"
            inputmode="numeric"
            autocomplete="one-time-code"
            required
            icon="i-lucide-key-round"
            size="lg"
            color="neutral"
            variant="outline"
          />
        </UFormField>
      </template>

      <template v-else>
        <UFormField
          label="Código de recuperación"
          name="recovery_code"
        >
          <UInput
            id="recovery_code"
            v-model="recoveryCode"
            class="w-full bg-elevated/40"
            type="text"
            required
            icon="i-lucide-key-round"
            size="lg"
            color="neutral"
            variant="outline"
          />
        </UFormField>
      </template>

      <UAlert
        v-if="error"
        color="error"
        variant="soft"
        icon="i-lucide-alert-circle"
        :description="error"
      />

      <UButton
        type="submit"
        color="primary"
        variant="solid"
        size="lg"
        block
        :loading="submitting"
        :disabled="submitting"
      >
        {{ submitting ? 'Verificando…' : 'Verificar' }}
      </UButton>
    </form>

    <template #footer>
      <button
        type="button"
        class="w-full text-sm text-muted underline-offset-4 hover:text-highlighted hover:underline"
        @click="useRecovery = !useRecovery"
      >
        {{ useRecovery ? 'Usar código de la aplicación' : 'Usar código de recuperación' }}
      </button>
    </template>
  </AuthLayout>
</template>
