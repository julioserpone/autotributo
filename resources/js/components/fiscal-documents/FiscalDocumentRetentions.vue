<script setup lang="ts">
import { ref, watch } from 'vue';

import { formatCents } from '@/lib/dashboard';
import { ApiError, getJson, patchJson } from '@/lib/api';
import {
    documentTypeLabels,
    type FiscalDocumentDetailApi,
    type FiscalDocumentRetentionApi,
} from '@/stores/fiscalDocuments';
import type { RetentionTable } from '@/stores/percentageTables';

interface RetentionRateOption {
    tax_type: string;
    code: string;
    rate: string | null;
    label: string;
}

const props = defineProps<{
    documentId: string;
    issueDate: string | null;
    retentions: FiscalDocumentRetentionApi[];
    loading?: boolean;
}>();

const emit = defineEmits<{
    updated: [];
}>();

const rates = ref<RetentionRateOption[]>([]);
const loadingRates = ref(false);
const savingLineId = ref<number | null>(null);
const error = ref<string | null>(null);
const supportDocumentOpen = ref(false);
const supportDocumentDetails = ref<FiscalDocumentDetailApi | null>(null);
const supportDocumentLoading = ref(false);
const supportDocumentError = ref<string | null>(null);
let rateRequest = 0;
let supportDocumentRequest = 0;

async function openSupportDocument(line: FiscalDocumentRetentionApi): Promise<void> {
    const request = ++supportDocumentRequest;
    supportDocumentDetails.value = null;
    supportDocumentError.value = null;
    supportDocumentOpen.value = true;

    if (line.support_document_type === null || line.document_number === null) {
        supportDocumentLoading.value = false;
        supportDocumentError.value = 'Faltan datos para localizar el comprobante de sustento.';

        return;
    }

    supportDocumentLoading.value = true;

    try {
        const response = await getJson<{ data: FiscalDocumentDetailApi }>(
            `/api/v1/fiscal_documents/${props.documentId}/retentions/${line.id}/supporting-document`,
        );

        if (request === supportDocumentRequest) {
            supportDocumentDetails.value = response.data;
        }
    } catch (caught: unknown) {
        if (request === supportDocumentRequest) {
            supportDocumentError.value = caught instanceof Error
                ? caught.message
                : 'No se pudo cargar el comprobante de sustento.';
        }
    } finally {
        if (request === supportDocumentRequest) {
            supportDocumentLoading.value = false;
        }
    }
}

function taxTypeLabel(taxType: string): string {
    return taxType === 'IR'
        ? 'Impuesto a la Renta'
        : taxType === 'IVA'
            ? 'IVA'
            : taxType;
}

function codeLabel(line: FiscalDocumentRetentionApi): string {
    return line.retention_code === null
        ? 'Código pendiente'
        : `Código ${line.retention_code}`;
}

function formatRate(value: string): string {
    const normalized = value.trim().replace(',', '.');
    const numeric = Number(normalized);

    if (normalized === '' || !Number.isFinite(numeric)) {
        return value;
    }

    return new Intl.NumberFormat('es-EC', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(numeric);
}

function formatDocumentNumber(value: string | null): string {
    if (value === null || value.trim() === '') {
        return 'Sin número';
    }

    const digits = value.replace(/\D/g, '');

    return digits.length === 15
        ? `${digits.slice(0, 3)}-${digits.slice(3, 6)}-${digits.slice(6)}`
        : value;
}

function supportDocumentTypeLabel(value: string | null): string {
    if (value === null || value === '') {
        return 'Tipo no especificado';
    }

    return documentTypeLabels[value] ?? `Documento tipo ${value}`;
}

function supportDocumentStatusLabel(value: string): string {
    return value === 'authorized'
        ? 'Autorizado'
        : value === 'pending'
            ? 'Pendiente'
            : value === 'rejected'
                ? 'Rechazado'
                : value;
}

function formatDate(value: string | null): string {
    if (value === null || value === '') {
        return 'Fecha no especificada';
    }

    const [year, month, day] = value.split('-');

    return year !== undefined && month !== undefined && day !== undefined
        ? `${day}/${month}/${year}`
        : value;
}

function normalizeRate(value: string | null): string | null {
    if (value === null) {
        return null;
    }

    const normalized = value.trim().replace(',', '.');

    if (!/^\d+(?:\.\d+)?$/.test(normalized)) {
        return null;
    }

    const [whole = '0', fraction = ''] = normalized.split('.');
    const trimmedWhole = whole.replace(/^0+(?=\d)/, '');
    const trimmedFraction = fraction.replace(/0+$/, '');

    return trimmedFraction === '' ? trimmedWhole : `${trimmedWhole}.${trimmedFraction}`;
}

function optionsFor(line: FiscalDocumentRetentionApi): Array<{ label: string; value: string }> {
    const lineRate = normalizeRate(line.rate);
    const candidates = rates.value.filter((rate) => (
        rate.tax_type === line.tax_type
        && (rate.rate === null || normalizeRate(rate.rate) === lineRate)
    ));

    return candidates.map((rate) => ({
        label: `${rate.code} · ${rate.label}`,
        value: rate.code,
    }));
}

async function loadRates(): Promise<void> {
    const types = [...new Set(props.retentions.filter((line) => line.requires_review).map((line) => line.tax_type))];
    const request = ++rateRequest;

    if (types.length === 0) {
        rates.value = [];
        error.value = null;
        loadingRates.value = false;

        return;
    }

    if (props.issueDate === null) {
        rates.value = [];
        loadingRates.value = false;
        error.value = 'No se pudo determinar la fecha para consultar los códigos vigentes.';

        return;
    }

    loadingRates.value = true;
    error.value = null;
    rates.value = [];

    try {
        const response = await getJson<{ data: RetentionTable[] }>('/api/v1/retention-tables?status=active');
        const neededTypes = new Set(types);
        const issueDate = props.issueDate;

        if (request === rateRequest) {
            rates.value = response.data
                .filter((table) => (
                    neededTypes.has(table.tax_type)
                    && table.status === 'active'
                    && table.effective_from <= issueDate
                    && (table.effective_to === null || table.effective_to >= issueDate)
                ))
                .flatMap((table) => table.rates.map((rate) => ({
                    tax_type: table.tax_type,
                    code: rate.code,
                    rate: rate.rate,
                    label: rate.label,
                })));
        }
    } catch (caught: unknown) {
        if (request === rateRequest) {
            error.value = caught instanceof Error
                ? caught.message
                : 'No se pudieron cargar los códigos de retención vigentes.';
        }
    } finally {
        if (request === rateRequest) {
            loadingRates.value = false;
        }
    }
}

async function assignCode(line: FiscalDocumentRetentionApi, code: string | undefined): Promise<void> {
    if (code === undefined || code === line.retention_code) {
        return;
    }

    savingLineId.value = line.id;
    error.value = null;

    try {
        await patchJson(`/api/v1/fiscal_documents/${props.documentId}/retentions/${line.id}`, {
            retention_code: code,
        });
        emit('updated');
    } catch (caught: unknown) {
        error.value = caught instanceof ApiError
            ? caught.message
            : caught instanceof Error
                ? caught.message
                : 'No se pudo asignar el código de retención.';
    } finally {
        savingLineId.value = null;
    }
}

watch(
    () => [
        props.issueDate,
        ...props.retentions
            .filter((line) => line.requires_review)
            .map((line) => `${line.id}:${line.tax_type}`),
    ],
    () => void loadRates(),
    { immediate: true },
);
</script>

<template>
  <section class="rounded-lg border border-default">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-default p-3">
      <div>
        <h3 class="text-xs font-medium text-highlighted">
          Retenciones practicadas
        </h3>
        <p class="mt-0.5 text-2xs text-muted">
          Valores retenidos y comprobante de sustento asociado.
        </p>
      </div>
      <UBadge
        v-if="retentions.length > 0"
        color="primary"
        variant="subtle"
        size="sm"
      >
        {{ retentions.length }} {{ retentions.length === 1 ? 'retención' : 'retenciones' }}
      </UBadge>
    </header>

    <div
      v-if="loading || loadingRates"
      class="space-y-2 p-3"
    >
      <div
        v-for="index in 2"
        :key="index"
        class="h-8 animate-pulse rounded bg-elevated"
      />
    </div>

    <UAlert
      v-if="error"
      color="error"
      variant="soft"
      icon="i-lucide-alert-circle"
      class="m-3"
      :description="error"
    />

    <p
      v-if="!loading && !loadingRates && retentions.length === 0"
      class="px-3 py-5 text-center text-xs text-muted"
    >
      No hay líneas de retención disponibles para este comprobante.
    </p>

    <ul
      v-if="!loading && retentions.length > 0"
      class="space-y-2 p-3"
    >
      <li
        v-for="line in retentions"
        :key="line.id"
        class="list-none rounded-lg border border-default bg-elevated/40 p-3"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0 space-y-1.5">
            <div class="flex flex-wrap items-center gap-1.5">
              <UBadge
                color="neutral"
                variant="solid"
                size="sm"
              >
                {{ line.tax_type }}
              </UBadge>
              <span class="font-mono text-xs font-semibold text-highlighted">
                {{ codeLabel(line) }}
              </span>
              <UBadge
                v-if="line.requires_review"
                color="warning"
                variant="subtle"
                size="xs"
              >
                Requiere clasificación
              </UBadge>
            </div>
            <p class="text-xs text-muted">
              {{ taxTypeLabel(line.tax_type) }}
              <span v-if="line.retention_rate"> · {{ line.retention_rate.label }}</span>
            </p>
          </div>
          <div class="rounded-md border border-primary/30 bg-primary/5 px-3 py-2 text-right">
            <p class="text-2xs uppercase tracking-wide text-muted">
              Valor retenido
            </p>
            <p class="font-mono text-base font-semibold tabular-nums text-highlighted">
              {{ formatCents(line.amount_cents) }}
            </p>
          </div>
        </div>

        <dl class="grid grid-cols-2 gap-2 rounded-md bg-muted/40 p-2.5">
          <div>
            <dt class="text-2xs text-muted">
              Base de retención
            </dt>
            <dd class="mt-0.5 font-mono text-xs tabular-nums text-highlighted">
              {{ formatCents(line.base_cents) }}
            </dd>
          </div>
          <div>
            <dt class="text-2xs text-muted">
              Porcentaje
            </dt>
            <dd class="mt-0.5 font-mono text-xs tabular-nums text-highlighted">
              {{ formatRate(line.rate) }} %
            </dd>
          </div>
        </dl>

        <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-default bg-default/40 p-2.5">
          <div class="min-w-0">
            <p class="text-2xs text-muted">
              Documento de sustento
            </p>
            <p class="mt-0.5 truncate font-mono text-xs font-medium text-highlighted">
              {{ supportDocumentTypeLabel(line.support_document_type) }}
              · {{ formatDocumentNumber(line.document_number) }}
            </p>
            <p class="mt-0.5 text-2xs text-muted">
              Emisión: {{ formatDate(line.support_document_date) }}
            </p>
          </div>
          <UButton
            v-if="line.document_number"
            color="primary"
            variant="link"
            size="xs"
            icon="i-lucide-file-search"
            label="Ver sustento"
            @click="openSupportDocument(line)"
          />
        </div>

        <USelect
          v-if="line.requires_review"
          :model-value="line.retention_code ?? ''"
          :items="optionsFor(line)"
          :disabled="savingLineId === line.id || optionsFor(line).length === 0"
          :loading="loadingRates || savingLineId === line.id"
          placeholder="Selecciona el código vigente"
          class="w-full"
          :ui="{ content: 'z-50' }"
          @update:model-value="(code) => void assignCode(line, code)"
        />
      </li>
    </ul>

    <UModal
      v-model:open="supportDocumentOpen"
      title="Documento de sustento"
      description="Información del comprobante asociado."
    >
      <template #body>
        <div
          v-if="supportDocumentLoading"
          role="status"
          aria-live="polite"
          class="py-8 text-center text-sm text-muted"
        >
          Cargando comprobante de sustento…
        </div>
        <UAlert
          v-else-if="supportDocumentError"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo cargar el comprobante de sustento"
          :description="supportDocumentError"
        />
        <div
          v-else-if="supportDocumentDetails"
          class="space-y-4"
        >
          <dl class="grid grid-cols-2 gap-3 rounded-lg border border-default bg-elevated/40 p-3">
            <div>
              <dt class="text-2xs uppercase tracking-wide text-muted">
                Tipo
              </dt>
              <dd class="mt-1 text-sm font-medium text-highlighted">
                {{ documentTypeLabels[supportDocumentDetails.document_type] ?? supportDocumentDetails.document_type }}
              </dd>
            </div>
            <div>
              <dt class="text-2xs uppercase tracking-wide text-muted">
                Fecha de emisión
              </dt>
              <dd class="mt-1 text-sm text-highlighted">
                {{ formatDate(supportDocumentDetails.issue_date) }}
              </dd>
            </div>
            <div>
              <dt class="text-2xs uppercase tracking-wide text-muted">
                Estado SRI
              </dt>
              <dd class="mt-1 text-sm font-medium text-highlighted">
                {{ supportDocumentStatusLabel(supportDocumentDetails.status) }}
              </dd>
            </div>
            <div class="col-span-2">
              <dt class="text-2xs uppercase tracking-wide text-muted">
                Número
              </dt>
              <dd class="mt-1 font-mono text-sm font-semibold text-highlighted">
                {{ formatDocumentNumber(supportDocumentDetails.number) }}
              </dd>
            </div>
            <div class="col-span-2">
              <dt class="text-2xs uppercase tracking-wide text-muted">
                Emisor
              </dt>
              <dd class="mt-1 text-sm font-medium text-highlighted">
                {{ supportDocumentDetails.issuer_name }}
              </dd>
              <dd class="font-mono text-xs text-muted">
                RUC {{ supportDocumentDetails.issuer_ruc }}
              </dd>
            </div>
            <div class="col-span-2">
              <dt class="text-2xs uppercase tracking-wide text-muted">
                Receptor
              </dt>
              <dd class="mt-1 text-sm text-highlighted">
                {{ supportDocumentDetails.receiver_name ?? 'No especificado' }}
              </dd>
              <dd
                v-if="supportDocumentDetails.receiver_ruc"
                class="font-mono text-xs text-muted"
              >
                RUC {{ supportDocumentDetails.receiver_ruc }}
              </dd>
            </div>
          </dl>

          <section class="overflow-hidden rounded-lg border border-default">
            <header class="border-b border-default bg-elevated/40 px-3 py-2">
              <h4 class="text-xs font-medium text-highlighted">
                Detalle de la factura
              </h4>
            </header>
            <ul
              v-if="supportDocumentDetails.items.length > 0"
              class="divide-y divide-default"
            >
              <li
                v-for="item in supportDocumentDetails.items"
                :key="item.line_number"
                class="flex flex-wrap items-start justify-between gap-2 px-3 py-2.5"
              >
                <div class="min-w-0">
                  <p class="text-xs font-medium text-highlighted">
                    {{ item.description }}
                  </p>
                  <p class="mt-0.5 text-2xs text-muted">
                    Base {{ formatCents(item.subtotal_cents) }}
                  </p>
                  <p
                    v-for="tax in item.taxes"
                    :key="`${item.line_number}-${tax.tax_code}-${tax.sri_percentage_code}`"
                    class="mt-0.5 text-2xs text-muted"
                  >
                    Impuesto {{ tax.tax_code }} · {{ tax.rate }} % · {{ formatCents(tax.amount_cents) }}
                  </p>
                </div>
                <span class="font-mono text-sm font-semibold tabular-nums text-highlighted">
                  {{ formatCents(item.total_cents) }}
                </span>
              </li>
            </ul>
            <p
              v-else
              class="px-3 py-4 text-center text-xs text-muted"
            >
              El comprobante no tiene líneas de detalle disponibles.
            </p>
            <div class="space-y-1 border-t border-default bg-elevated/40 px-3 py-2.5">
              <div class="flex items-center justify-between text-xs text-muted">
                <span>Subtotal</span>
                <span class="font-mono tabular-nums">{{ formatCents(supportDocumentDetails.subtotal_cents) }}</span>
              </div>
              <div class="flex items-center justify-between text-xs text-muted">
                <span>Impuestos</span>
                <span class="font-mono tabular-nums">{{ formatCents(supportDocumentDetails.tax_cents) }}</span>
              </div>
              <div class="flex items-center justify-between border-t border-default pt-2 text-sm font-semibold text-highlighted">
                <span>Total factura</span>
                <span class="font-mono tabular-nums">{{ formatCents(supportDocumentDetails.total_cents) }}</span>
              </div>
            </div>
          </section>
        </div>
      </template>
      <template #footer>
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          label="Cerrar"
          @click="supportDocumentOpen = false"
        />
      </template>
    </UModal>
  </section>
</template>
