<script setup lang="ts">
import { computed, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';

import AuthLayout from '@/layouts/AuthLayout.vue';
import { useAuthStore } from '@/stores/auth';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

const email = ref('');
const password = ref('');
const remember = ref(false);
const submitting = ref(false);

/** Ruta interna a la que volver tras iniciar sesión (módulo previo). */
const redirectTarget = computed<string | null>(() => {
    const value = route.query.redirect;

    if (typeof value !== 'string' || value === '' || ! value.startsWith('/')) {
        return null;
    }

    return value;
});

const sessionExpired = computed(() => route.query.expired === '1');

async function submit(): Promise<void> {
    if (submitting.value) {
        return;
    }

    submitting.value = true;
    auth.error = null;

    try {
        const result = await auth.login({
            email: email.value,
            password: password.value,
            remember: remember.value,
        });

        if (result?.two_factor_required) {
            await router.push({ name: 'two-factor-challenge', query: route.query });
        } else if (result?.two_factor_setup_required) {
            await router.push({ name: 'two-factor-setup' });
        } else {
            await router.push(redirectTarget.value ?? { name: 'dashboard' });
        }
    } catch {
        // El mensaje ya quedó en el store.
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
  <AuthLayout
    title="Iniciar sesión"
    subtitle="Accede con las credenciales de tu estudio para continuar."
  >
    <form
      class="space-y-4"
      @submit.prevent="submit"
    >
      <UFormField
        label="Correo"
        name="email"
      >
        <UInput
          id="email"
          v-model="email"
          class="w-full bg-elevated/40"
          type="email"
          autocomplete="username"
          required
          icon="i-lucide-mail"
          size="lg"
          color="neutral"
          variant="outline"
        />
      </UFormField>

      <UFormField
        label="Contraseña"
        name="password"
      >
        <UInput
          id="password"
          v-model="password"
          class="w-full bg-elevated/40"
          type="password"
          autocomplete="current-password"
          required
          icon="i-lucide-lock"
          size="lg"
          color="neutral"
          variant="outline"
        />
      </UFormField>

      <UCheckbox
        v-model="remember"
        label="Recordarme"
      />

      <UAlert
        v-if="sessionExpired && !auth.error"
        color="info"
        variant="soft"
        icon="i-lucide-clock"
        title="Tu sesión expiró por inactividad"
        description="Vuelve a iniciar sesión para continuar donde estabas."
      />

      <UAlert
        v-if="auth.error"
        color="error"
        variant="soft"
        icon="i-lucide-alert-circle"
        :description="auth.error"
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
        {{ submitting ? 'Ingresando…' : 'Ingresar' }}
      </UButton>
    </form>

    <template #footer>
      <p class="text-center text-sm text-muted">
        <RouterLink
          :to="{ name: 'forgot-password' }"
          class="text-highlighted underline-offset-4 hover:underline"
        >
          ¿Olvidaste tu contraseña?
        </RouterLink>
      </p>
    </template>
  </AuthLayout>
</template>
