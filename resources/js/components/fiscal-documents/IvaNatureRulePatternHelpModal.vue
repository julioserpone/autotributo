<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ open: boolean }>();
const emit = defineEmits<{ 'update:open': [value: boolean] }>();

const openModel = computed({
    get: () => props.open,
    set: (value: boolean) => emit('update:open', value),
});
</script>

<template>
  <UModal
    v-model:open="openModel"
    title="Cómo usar el patrón"
    description="Una regla asigna naturaleza IVA a las líneas que coinciden con el patrón. No es una expresión regular y nunca pisa una captura manual."
    :ui="{ content: 'sm:max-w-2xl' }"
  >
    <template #body>
      <div class="max-h-[70vh] space-y-5 overflow-y-auto pr-1 text-sm">
        <section class="rounded-lg border border-default bg-elevated/50 p-4">
          <h3 class="font-semibold text-highlighted">
            Cómo analizar el ítem antes de crear la regla
          </h3>
          <ol class="mt-2 list-decimal space-y-2 pl-5 text-muted">
            <li>Abre un comprobante y revisa las líneas que quieres clasificar de forma repetitiva.</li>
            <li>Prefiere el <strong>código principal</strong> cuando el proveedor lo use de forma estable para el mismo bien o servicio.</li>
            <li>Usa la <strong>descripción</strong> solo si el código falta, es genérico o agrupa ítems con distinta naturaleza.</li>
            <li>Evita patrones demasiado amplios: la regla debe identificar una naturaleza IVA concreta, no una familia completa de gastos.</li>
          </ol>
        </section>

        <section>
          <h3 class="font-semibold text-highlighted">
            Coincidencia por código principal
          </h3>
          <p class="mt-1 text-muted">
            Compara contra el <code class="rounded bg-elevated px-1 py-0.5 font-mono text-xs">codigoPrincipal</code> del XML. Ignora mayúsculas y espacios al inicio o al final, pero el código debe ser exacto.
          </p>
          <div class="mt-3 overflow-x-auto rounded-lg border border-default">
            <table class="w-full text-left text-xs">
              <tbody class="divide-y divide-default">
                <tr>
                  <th class="w-32 px-3 py-2 font-medium text-muted">
                    Patrón
                  </th>
                  <td class="px-3 py-2">
                    <code class="font-mono text-highlighted">COAD_001</code>
                  </td>
                </tr>
                <tr>
                  <th class="px-3 py-2 font-medium text-muted">
                    Coincide
                  </th>
                  <td class="px-3 py-2 text-muted">
                    <code class="font-mono">COAD_001</code>, <code class="font-mono">coad_001</code>, <code class="font-mono"> COAD_001 </code>
                  </td>
                </tr>
                <tr>
                  <th class="px-3 py-2 font-medium text-muted">
                    No coincide
                  </th>
                  <td class="px-3 py-2 text-muted">
                    <code class="font-mono">COAD_001-A</code>, <code class="font-mono">COAD_002</code>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section>
          <h3 class="font-semibold text-highlighted">
            Coincidencia por descripción
          </h3>
          <p class="mt-1 text-muted">
            Compara contra la descripción normalizada del ítem: se eliminan acentos, se pasa a mayúsculas, se colapsan los espacios repetidos y se recortan los extremos. El texto resultante debe ser exacto.
          </p>
          <div class="mt-3 overflow-x-auto rounded-lg border border-default">
            <table class="w-full text-left text-xs">
              <tbody class="divide-y divide-default">
                <tr>
                  <th class="w-32 px-3 py-2 font-medium text-muted">
                    Patrón
                  </th>
                  <td class="px-3 py-2">
                    <code class="font-mono text-highlighted">SERVICIO DE INTERNET</code>
                  </td>
                </tr>
                <tr>
                  <th class="px-3 py-2 font-medium text-muted">
                    Coincide
                  </th>
                  <td class="px-3 py-2 text-muted">
                    <code class="font-mono">Servicio de Internet</code>, <code class="font-mono">SERVICIO   DE INTERNET</code>, <code class="font-mono">servício de internet</code>
                  </td>
                </tr>
                <tr>
                  <th class="px-3 py-2 font-medium text-muted">
                    No coincide
                  </th>
                  <td class="px-3 py-2 text-muted">
                    <code class="font-mono">Servicio de internet fibra</code>, <code class="font-mono">Internet</code>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="rounded-lg border border-info/40 bg-info/5 p-4">
          <h3 class="font-semibold text-highlighted">
            Cómo se aplica la regla
          </h3>
          <ul class="mt-2 list-inside list-disc space-y-1 text-muted">
            <li>Solo afecta líneas <strong>pendientes</strong> de comprobantes con la dirección de la regla.</li>
            <li>No modifica períodos cerrados ni líneas ya confirmadas por una persona.</li>
            <li>Si dos reglas coinciden, gana la de <strong>código principal</strong> sobre la de descripción.</li>
            <li>La captura manual siempre prevalece; puedes revertir una línea a pendiente si necesitas corregirla.</li>
            <li>Eliminar una regla no cambia las líneas que ya aplicó.</li>
          </ul>
        </section>

        <p class="text-xs text-muted">
          La naturaleza IVA sigue siendo una decisión explícita del contador: la regla no se deduce de la tarifa ni del código de porcentaje del SRI.
        </p>
      </div>
    </template>

    <template #footer>
      <div class="flex w-full justify-end">
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          label="Cerrar"
          @click="openModel = false"
        />
      </div>
    </template>
  </UModal>
</template>
