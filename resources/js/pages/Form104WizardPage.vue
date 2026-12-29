<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';

import { useRoute, useRouter } from 'vue-router';

import AppShell from '@/layouts/AppShell.vue';
import AppPage from '@/components/layout/AppPage.vue';
import CompanyRequiredEmptyState from '@/components/companies/CompanyRequiredEmptyState.vue';
import Form104OfficialGrid from '@/components/form104/Form104OfficialGrid.vue';
import Form104CoveragePanel from '@/components/form104/Form104CoveragePanel.vue';
import { useMediaQuery } from '@/composables/useMediaQuery';
import { useCompanyStore } from '@/stores/company';
import {
    useForm104Store,
    type Form104Line,
    type Form104ProfileQuestion,
    type PeriodKind,
} from '@/stores/form104';
import { formatCents } from '@/lib/dashboard';
import {
    declarationStatusColor,
    declarationStatusLabel,
    periodKindLabel,
    startMonthForKind,
} from '@/lib/form104';

/**
 * Asistente del Formulario 104 (F5-09b/F5-09g).
 *
 * Reproduce los cuatro pasos del portal del SRI en un stepper de Nuxt UI:
 * período fiscal, cuestionario, formulario por acordeones y resumen. El botón
 * de avance queda deshabilitado hasta que la etapa cumple su requisito y el
 * stepper no deja saltar a un paso posterior. Solo se usa para crear o editar
 * un borrador: una declaración cerrada se consulta en
 * `Form104DeclarationViewPage`, con la réplica del formulario en lectura.
 */
type StepKey = 'period' | 'questions' | 'form' | 'summary';

/**
 * Avance del asistente que sobrevive a un refresco de la página (F5-09g).
 *
 * Se guarda por empresa y por borrador/declaración en `sessionStorage`: el
 * paso activo, el período elegido y las respuestas aún no confirmadas del
 * cuestionario. Los overrides del formulario ya se persisten en el backend.
 */
interface PersistedWizardProgress {
    step: StepKey;
    year: number;
    month: number;
    period_kind: PeriodKind;
    answers: Record<string, boolean>;
    change_reason: string;
}

const progressStoragePrefix = 'autotributo:form104:wizard:';

function progressKey(companyId: string, declarationId: number | null): string {
    return `${progressStoragePrefix}${companyId}:${declarationId ?? 'new'}`;
}

function isStepKey(value: unknown): value is StepKey {
    return value === 'period' || value === 'questions' || value === 'form' || value === 'summary';
}

function isPeriodKind(value: unknown): value is PeriodKind {
    return value === 'monthly' || value === 'semestral' || value === 'annual';
}

function readProgress(
    companyId: string,
    declarationId: number | null,
): PersistedWizardProgress | null {
    try {
        const raw = window.sessionStorage.getItem(progressKey(companyId, declarationId));

        if (raw === null) {
            return null;
        }

        const parsed = JSON.parse(raw) as Partial<PersistedWizardProgress> | null;

        if (parsed === null || typeof parsed !== 'object' || !isStepKey(parsed.step)) {
            return null;
        }

        if (typeof parsed.year !== 'number' || typeof parsed.month !== 'number' || !isPeriodKind(parsed.period_kind)) {
            return null;
        }

        const storedAnswers: Record<string, boolean> = {};

        if (parsed.answers !== undefined && typeof parsed.answers === 'object' && parsed.answers !== null) {
            for (const [key, value] of Object.entries(parsed.answers)) {
                if (typeof value === 'boolean') {
                    storedAnswers[key] = value;
                }
            }
        }

        return {
            step: parsed.step,
            year: parsed.year,
            month: parsed.month,
            period_kind: parsed.period_kind,
            answers: storedAnswers,
            change_reason: typeof parsed.change_reason === 'string' ? parsed.change_reason : '',
        };
    } catch {
        return null;
    }
}

const companyStore = useCompanyStore();
const store = useForm104Store();
const route = useRoute();
const router = useRouter();

const isCompact = useMediaQuery('(max-width: 767px)').matches;
const currentYear = new Date().getFullYear();

const emptyStateReady = computed(
    () => companyStore.loaded && !companyStore.loading && !companyStore.hasCompany,
);

const draft = computed(() => store.draft);
const period = computed(() => draft.value?.period ?? null);
const profile = computed(() => draft.value?.profile ?? null);
const declaration = computed(() => store.declaration);

const declarationId = computed<number | null>(() => {
    const raw = route.params.declarationId;

    if (typeof raw !== 'string' || raw === '') {
        return null;
    }

    const parsed = Number(raw);

    return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
});

const readOnly = ref(false);
const step = ref<StepKey>('period');
const profileError = ref('');
const periodError = ref('');
const changeReason = ref('');
const overrideLine = ref<Form104Line | null>(null);
const overrideReason = ref('');
const overrideError = ref('');

const answers = reactive<Record<string, boolean>>({});

/** Evita escribir estado intermedio mientras se recarga o cambia el período. */
let persistenceEnabled = false;

type OrderedQuestion = Form104ProfileQuestion & { depth: number };

/**
 * Preguntas en el orden del portal como árbol en profundidad:
 * 1 → 1.1 … 1.4 → 1.4.1 / 1.4.2 → 1.5 … 1.8. Cada pregunta aparece una sola
 * vez; las hijas se ubican inmediatamente después de su padre.
 */
const orderedQuestions = computed<OrderedQuestion[]>(() => {
    const questions = profile.value?.questions ?? [];
    const byPosition = (left: Form104ProfileQuestion, right: Form104ProfileQuestion) => left.position - right.position;
    const rootKey = questions.find((question) => !question.parent)?.key ?? null;
    const childrenOf = (parent: string | null): Form104ProfileQuestion[] =>
        questions
            .filter((candidate) => (candidate.parent ?? null) === parent)
            .sort(byPosition);

    const walk = (parent: string | null, depth: number): OrderedQuestion[] =>
        childrenOf(parent).flatMap((question) => [
            { ...question, depth },
            ...walk(question.key, depth + 1),
        ]);

    if (rootKey === null) {
        return questions.map((question) => ({ ...question, depth: 0 }));
    }

    const root = questions.find((question) => question.key === rootKey)!;

    return [
        { ...root, depth: 0 },
        ...walk(root.key, 1),
    ];
});

/** Una subpregunta se muestra solo si su padre está en «Sí» (1.4.1/1.4.2 solo si 1.4 = Sí). */
function isQuestionVisible(question: Form104ProfileQuestion): boolean {
    if (question.parent === undefined || question.parent === null) {
        return true;
    }

    // Las hijas directas de la raíz 1 siempre se muestran; las de 1.4.1/1.4.2
    // dependen de la respuesta de su padre.
    if (question.parent === 'requires_values') {
        return true;
    }

    return answers[question.parent] === true;
}

/** Numeración visible (`1`, `1.1`, `1.4.1`…); cae a `position` si falta `number`. */
function questionNumber(question: Form104ProfileQuestion): string {
    return question.number ?? `${question.position}.`;
}

const missingMandatory = computed(
    () => profile.value?.questions.some(
        (question) => question.mandatory && typeof answers[question.key] !== 'boolean',
    ) ?? false,
);

/** Hay respuestas de criterio distintas de las confirmadas. */
const answersDirty = computed(() => {
    if (profile.value === null) {
        return false;
    }

    return profile.value.questions.some(
        (question) => typeof question.answer === 'boolean' && answers[question.key] !== question.answer,
    );
});

/** El período tiene comprobantes agregados: es la condición del paso 1. */
const periodReady = computed(
    () => draft.value !== null
        && draft.value.period.has_period
        && draft.value.period.aggregation_status === 'completed',
);

const canSave = computed(
    () => periodReady.value && !store.loading,
);

const canEnterQuestions = computed(() => readOnly.value || periodReady.value);

const canEnterForm = computed(
    () => canEnterQuestions.value
        && profile.value?.confirmed === true
        && !answersDirty.value,
);

const canEnterSummary = computed(
    () => canEnterForm.value && canSave.value,
);

const stepperItems = computed(() => [
    {
        value: 'period' as StepKey,
        title: 'Período fiscal',
        description: period.value?.period_label ?? 'Elige año y periodicidad',
        disabled: false,
    },
    {
        value: 'questions' as StepKey,
        title: 'Preguntas',
        description: profile.value?.confirmed ? 'Cuestionario confirmado' : 'Pendiente de responder',
        disabled: !canEnterQuestions.value,
    },
    {
        value: 'form' as StepKey,
        title: 'Formulario',
        description: 'Casilleros del período',
        disabled: !canEnterForm.value,
    },
    {
        value: 'summary' as StepKey,
        title: 'Resumen',
        description: 'Borrador o definitiva',
        disabled: !canEnterSummary.value,
    },
]);

const stepIndex = computed(
    () => stepperItems.value.findIndex((item) => item.value === step.value),
);

const previousKey = computed<StepKey | null>(() => {
    const index = stepIndex.value;

    return index > 0 ? stepperItems.value[index - 1]?.value ?? null : null;
});

const nextKey = computed<StepKey | null>(() => {
    const index = stepIndex.value;

    return index >= 0 && index < stepperItems.value.length - 1
        ? stepperItems.value[index + 1]?.value ?? null
        : null;
});

const nextLabel = computed(() => {
    if (readOnly.value) {
        return 'Continuar';
    }

    if (step.value === 'period') {
        return 'Continuar';
    }

    if (step.value === 'questions') {
        return 'Guardar respuestas y continuar';
    }

    return 'Continuar al resumen';
});

const canGoNext = computed(() => {
    if (readOnly.value) {
        return nextKey.value !== null;
    }

    if (step.value === 'period') {
        return canEnterQuestions.value;
    }

    if (step.value === 'questions') {
        return profile.value !== null && !missingMandatory.value;
    }

    if (step.value === 'form') {
        return canEnterSummary.value;
    }

    return false;
});

const nextLoading = computed(
    () => store.savingProfile || store.loading || store.saving || store.finalizing,
);

const requiresReason = computed(
    () => declaration.value !== null && declaration.value.status !== 'draft' && !readOnly.value,
);

const statusLabel = computed(
    () => declaration.value?.status_label ?? declarationStatusLabel(declaration.value?.status),
);

const linesByField = computed(() => {
    const map = new Map<string, Form104Line>();

    for (const line of store.lines) {
        map.set(line.field, line);
    }

    return map;
});

const summaryFields: { field: string; label: string }[] = [
    { field: '601', label: 'Impuesto causado' },
    { field: '602', label: 'Crédito tributario aplicable' },
    { field: '699', label: 'Total impuesto a pagar por percepción' },
    { field: '859', label: 'Total consolidado de IVA' },
    { field: '902', label: 'Total impuesto a pagar' },
    { field: '999', label: 'Total pagado' },
];

const summary = computed(() => summaryFields
    .map(({ field, label }) => ({ field, label, line: linesByField.value.get(field) }))
    .filter((row): row is { field: string; label: string; line: Form104Line } => row.line !== undefined));

const periodKindValue = computed<string>({
    get: () => store.periodKind,
    set: (value) => {
        void changeKind(value as PeriodKind);
    },
});

const yearValue = computed<string>({
    get: () => String(store.year),
    set: (value) => {
        void changeYear(Number(value));
    },
});

const monthValue = computed<string>({
    get: () => {
        const value = String(store.month);
        const options = monthItems.value;

        // Si el mes quedó fuera de las opciones de la periodicidad activa
        // (por ejemplo tras navegar al Formulario calculado), se muestra la
        // opción válida más cercana en vez del número crudo.
        return options.some((option) => option.value === value)
            ? value
            : (options[0]?.value ?? value);
    },
    set: (value) => {
        void changeMonth(Number(value));
    },
});

const kindItems = computed(() => {
    const items: { label: string; value: string }[] = [
        { label: 'Mensual', value: 'monthly' },
        { label: 'Semestral', value: 'semestral' },
    ];

    // Una declaración histórica puede conservar una periodicidad que ya no
    // corresponde al parámetro actual del contribuyente; en consulta debe
    // seguir mostrándose.
    if (!items.some((item) => item.value === (store.periodKind as string))) {
        items.push({ label: periodKindLabel(store.periodKind), value: store.periodKind });
    }

    return items;
});

const yearItems = computed(() => Array.from({ length: 8 }, (_, index) => {
    const year = currentYear - index;

    return { label: String(year), value: String(year) };
}));

const monthItems = computed(() => store.periodOptions.map((option) => ({
    label: option.label,
    value: String(option.month),
})));

function syncAnswers(): void {
    for (const key of Object.keys(answers)) {
        delete answers[key];
    }

    for (const [key, value] of Object.entries(profile.value?.answers ?? {})) {
        answers[key] = value;
    }

    for (const question of profile.value?.questions ?? []) {
        if (typeof answers[question.key] === 'boolean') {
            continue;
        }

        if (question.answer !== null) {
            answers[question.key] = question.answer;

            continue;
        }

        // 1.7 (materiales de construcción) y 1.8 (sustitutiva) nacen en «No» y
        // el usuario puede cambiarlas.
        if (question.editable) {
            answers[question.key] = false;
        }
    }
}

/** Texto del switch: distingue una respuesta aún no elegida. */
function answerLabel(key: string): string {
    const value = answers[key];

    if (value === true) {
        return 'Sí';
    }

    if (value === false) {
        return 'No';
    }

    return 'Sin responder';
}

function companyId(): string | null {
    return companyStore.activeCompany?.id ?? null;
}

function persistProgress(): void {
    if (!persistenceEnabled || readOnly.value || draft.value === null) {
        return;
    }

    const id = companyId();

    if (id === null) {
        return;
    }

    const storedAnswers: Record<string, boolean> = {};

    for (const question of profile.value?.questions ?? []) {
        const value = answers[question.key];

        if (question.editable && typeof value === 'boolean') {
            storedAnswers[question.key] = value;
        }
    }

    const progress: PersistedWizardProgress = {
        step: step.value,
        year: store.year,
        month: store.month,
        period_kind: store.periodKind,
        answers: storedAnswers,
        change_reason: changeReason.value,
    };

    try {
        window.sessionStorage.setItem(progressKey(id, declarationId.value), JSON.stringify(progress));
    } catch {
        // El almacenamiento puede estar deshabilitado; el asistente sigue funcionando.
    }
}

function clearProgress(): void {
    const id = companyId();

    if (id === null) {
        return;
    }

    try {
        window.sessionStorage.removeItem(progressKey(id, declarationId.value));
    } catch {
        // Sin almacenamiento no hay nada que limpiar.
    }
}

/**
 * Restaura un paso solo si sigue siendo accesible con el borrador actual; si
 * el perfil cambió o faltan respuestas, cae al primer paso válido.
 */
function restoreStep(target: StepKey): StepKey {
    if (target === 'summary' && canEnterSummary.value) {
        return 'summary';
    }

    if ((target === 'form' || target === 'summary') && canEnterForm.value) {
        return 'form';
    }

    if (target !== 'period' && canEnterQuestions.value) {
        return 'questions';
    }

    return 'period';
}

function applyPersistedProgress(saved: PersistedWizardProgress): void {
    for (const question of profile.value?.questions ?? []) {
        if (!question.editable) {
            continue;
        }

        const value = saved.answers[question.key];

        if (typeof value === 'boolean') {
            answers[question.key] = value;
        }
    }

    if (saved.change_reason !== '') {
        changeReason.value = saved.change_reason;
    }

    step.value = restoreStep(saved.step);
}

async function refresh(): Promise<void> {
    const id = companyId();

    if (id === null) {
        store.reset();

        return;
    }

    await store.fetchDraft(id);
    await store.fetchDeclaration(id);
    await store.fetchCoverage(id);
    syncAnswers();
}

/** F5-09h: carga la cobertura del borrador o de la declaración consultada. */
async function loadCoverage(): Promise<void> {
    const id = companyId();

    if (id === null) {
        return;
    }

    if (readOnly.value && declarationId.value !== null) {
        await store.fetchCoverage(id, declarationId.value);

        return;
    }

    await store.fetchCoverage(id);
}

/**
 * Carga el asistente: nueva declaración, edición de un borrador o consulta de
 * un borrador sin modificarlo. Si el identificador corresponde a una declaración
 * cerrada, se redirige a la vista de lectura del formulario.
 */
async function load(): Promise<void> {
    const id = companyId();

    if (id === null) {
        store.reset();

        return;
    }

    persistenceEnabled = false;

    const savedId = declarationId.value;

    if (savedId !== null) {
        const saved = await store.fetchDeclarationById(id, savedId);

        if (saved === null) {
            return;
        }

        if (saved.status !== 'draft') {
            // Una declaración cerrada se consulta con la réplica del formulario
            // oficial en solo lectura, no con el asistente.
            await router.replace({
                name: 'form-104-declaration-view',
                params: { declarationId: saved.id },
            });

            return;
        }

        // «Ver» sobre un borrador abre el asistente en consulta; «Editar» lo
        // abre para modificarlo.
        const viewOnly = route.query.mode === 'view';

        if (viewOnly) {
            readOnly.value = true;
            step.value = 'period';
            store.hydrateDeclaration(saved);
            await store.fetchCoverage(id, saved.id);
            syncAnswers();

            return;
        }

        const progress = readProgress(id, savedId);

        readOnly.value = false;
        store.setPeriod(saved.year, saved.month, saved.period_kind);
        await store.fetchDraft(id);
        await store.fetchCoverage(id);
        syncAnswers();

        if (progress !== null
            && progress.year === saved.year
            && progress.month === saved.month
            && progress.period_kind === saved.period_kind) {
            applyPersistedProgress(progress);
        } else {
            step.value = 'period';
        }

        persistenceEnabled = true;
        persistProgress();

        return;
    }

    readOnly.value = false;

    // La periodicidad del contribuyente es el valor por defecto del asistente
    // (se configura en el perfil tributario y puede ser mensual o semestral).
    const companyKind = companyStore.activeCompany?.iva_periodicity ?? 'monthly';
    const progress = readProgress(id, null);

    if (progress !== null) {
        store.setPeriod(progress.year, progress.month, progress.period_kind);
    } else if (store.periodKind !== companyKind) {
        store.setPeriod(store.year, startMonthForKind(companyKind, store.month), companyKind);
    }

    await refresh();

    if (progress !== null) {
        applyPersistedProgress(progress);
    } else {
        step.value = 'period';
    }

    persistenceEnabled = true;
    persistProgress();
}

function setAnswer(key: string, value: boolean): void {
    answers[key] = value;
    profileError.value = '';
}

async function changeKind(kind: PeriodKind): Promise<void> {
    if (readOnly.value) {
        return;
    }

    persistenceEnabled = false;
    clearProgress();

    // Al pasar a semestral se conserva el semestre que contiene el mes
    // seleccionado (enero–junio o julio–diciembre), no siempre el primero.
    // Así quien declara en noviembre ve el segundo semestre y sus retenciones.
    const startMonth = startMonthForKind(kind, store.month);

    store.setPeriod(store.year, startMonth, kind);
    periodError.value = '';
    step.value = 'period';

    await refresh();

    persistenceEnabled = true;
    persistProgress();
}

async function changeYear(year: number): Promise<void> {
    if (readOnly.value) {
        return;
    }

    persistenceEnabled = false;
    clearProgress();

    store.setPeriod(year, store.month);
    periodError.value = '';
    step.value = 'period';

    await refresh();

    persistenceEnabled = true;
    persistProgress();
}

async function changeMonth(month: number): Promise<void> {
    if (readOnly.value) {
        return;
    }

    persistenceEnabled = false;
    clearProgress();

    store.setPeriod(store.year, month);
    periodError.value = '';
    step.value = 'period';

    await refresh();

    persistenceEnabled = true;
    persistProgress();
}

/**
 * Crea o recalcula el período seleccionado.
 *
 * Un período semestral o anual recién elegido no existe hasta que se agregan
 * sus comprobantes. Sin esto el asistente quedaría bloqueado sin una salida
 * visible, así que el primer paso ofrece la misma acción de la bandeja de
 * comprobantes y vuelve a leer el borrador al terminar.
 */
async function recomputePeriod(): Promise<void> {
    const id = companyId();

    if (id === null || readOnly.value) {
        return;
    }

    periodError.value = '';

    const ok = await store.recompute(id);

    await refresh();

    const previousStep = step.value;

    if (!ok || !periodReady.value) {
        periodError.value = store.error
            ?? 'No se pudieron recalcular los agregados del período. Revisa la sincronización con el SRI.';

        return;
    }

    // Si se recalculó desde el paso de período se vuelve allí (no hay cambio);
    // si vino del formulario (paso 3), la estancia se conserva y se refresca
    // el borrador con los agregados nuevos.
    step.value = previousStep;
}

async function saveQuestionnaire(): Promise<boolean> {
    const id = companyId();

    if (id === null) {
        return false;
    }

    if (missingMandatory.value) {
        profileError.value = 'Responde todas las preguntas obligatorias antes de continuar.';

        return false;
    }

    profileError.value = '';

    const payload: Record<string, boolean> = {};

    for (const question of profile.value?.questions ?? []) {
        const value = answers[question.key];

        if (typeof value === 'boolean') {
            payload[question.key] = value;
        }
    }

    const ok = await store.saveProfile(id, payload);

    if (ok) {
        syncAnswers();
    } else {
        profileError.value = store.lifecycleError ?? 'No se pudo guardar el cuestionario.';
    }

    return ok;
}

async function goNext(): Promise<void> {
    if (readOnly.value) {
        if (nextKey.value !== null) {
            step.value = nextKey.value;
        }

        return;
    }

    if (step.value === 'period') {
        if (!canEnterQuestions.value) {
            periodError.value = 'El período todavía no tiene comprobantes agregados. Sincroniza con el SRI o recalcula los agregados.';

            return;
        }

        step.value = 'questions';

        return;
    }

    if (step.value === 'questions') {
        if (await saveQuestionnaire()) {
            step.value = 'form';
        }

        return;
    }

    if (step.value === 'form') {
        if (!canEnterSummary.value) {
            profileError.value = 'Confirma el cuestionario antes de guardar la declaración.';

            return;
        }

        step.value = 'summary';
    }
}

function goBack(): void {
    if (previousKey.value !== null) {
        step.value = previousKey.value;
    }
}

async function saveDraft(): Promise<void> {
    const id = companyId();

    if (id === null) {
        return;
    }

    if (requiresReason.value && changeReason.value.trim() === '') {
        store.lifecycleError = 'Indica el motivo del cambio para generar una versión nueva.';

        return;
    }

    if (await store.saveDraft(id, changeReason.value)) {
        persistenceEnabled = false;
        clearProgress();
        await router.push({ name: 'form-104', query: { saved: 'draft' } });
    }
}

async function saveDefinitive(): Promise<void> {
    const id = companyId();

    if (id === null) {
        return;
    }

    if (requiresReason.value && changeReason.value.trim() === '') {
        store.saveError = 'Indica el motivo del cambio: la declaración anterior ya está cerrada.';

        return;
    }

    if (await store.finalizeDeclaration(id, changeReason.value)) {
        persistenceEnabled = false;
        clearProgress();
        await router.push({ name: 'form-104', query: { saved: 'definitive' } });
    }
}

async function switchToEdit(): Promise<void> {
    if (declaration.value === null) {
        return;
    }

    await router.replace({
        name: 'form-104-declaration-edit',
        params: { declarationId: declaration.value.id },
    });

    await load();
}

function backToList(): void {
    void router.push({ name: 'form-104' });
}

/**
 * Edición de un casillero del formulario: el grid ya valida el valor numérico
 * y solo se pide el motivo para que la cifra quede auditada.
 */
function onOverride(line: Form104Line): void {
    overrideLine.value = line;
    overrideReason.value = line.override_reason ?? '';
    overrideError.value = '';
}

function closeOverride(): void {
    overrideLine.value = null;
    overrideReason.value = '';
    overrideError.value = '';
}

async function confirmOverride(): Promise<void> {
    const id = companyId();
    const line = overrideLine.value;

    if (id === null || line === null || line.value_cents === null) {
        return;
    }

    if (overrideReason.value.trim() === '') {
        overrideError.value = 'Indica el motivo: una cifra fiscal confirmada debe poder auditarse.';

        return;
    }

    const ok = await store.saveOverride(id, line.field, line.value_cents, overrideReason.value.trim());

    if (ok) {
        closeOverride();
    } else {
        overrideError.value = store.error ?? 'No se pudo guardar el casillero.';
    }
}

async function onClearOverride(line: Form104Line): Promise<void> {
    const id = companyId();

    if (id === null) {
        return;
    }

    await store.deleteOverride(id, line.field);
}

onMounted(async () => {
    // El store es compartido con el Formulario calculado: si aquel dejó el
    // mes fuera de las opciones de la periodicidad, se normaliza aquí.
    store.setPeriod(store.year, store.month, store.periodKind);

    if (!companyStore.loaded) {
        await companyStore.fetchCompanies();
    }

    await load();
});

watch(
    () => companyStore.activeCompany?.id,
    () => {
        void load();
    },
);

// Cualquier avance del asistente (paso, período, respuestas o motivo) queda
// guardado para sobrevivir a un refresco accidental de la página.
watch(
    [step, () => store.year, () => store.month, () => store.periodKind, () => ({ ...answers }), changeReason],
    () => {
        persistProgress();
    },
    { deep: true },
);
</script>

<template>
  <AppShell>
    <AppPage
      :title="readOnly ? 'Declaración del Formulario 104' : 'Asistente del Formulario 104'"
      :description="readOnly
        ? 'Consulta la foto guardada de la declaración: período, cuestionario y casilleros.'
        : 'Período fiscal, cuestionario, formulario y guardado del IVA.'"
    >
      <!-- Acciones bajo el encabezado: la barra queda fija y deja libre el
           título en pantallas pequeñas. -->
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
        <UButton
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-table-2"
          label="Formulario calculado"
          class="h-8 shrink-0"
          :to="{ name: 'form-104-data', query: { year: store.year, month: store.month, period_kind: store.periodKind } }"
        />
        <UButton
          v-if="readOnly && declaration && declaration.status === 'draft'"
          color="primary"
          size="sm"
          icon="i-lucide-pencil"
          label="Editar borrador"
          class="h-8 shrink-0"
          @click="switchToEdit"
        />
      </template>

      <CompanyRequiredEmptyState
        v-if="emptyStateReady"
        description="Sin un contribuyente activo no hay comprobantes que consolidar en el 104."
      />

      <template v-else>
        <UAlert
          v-if="store.error"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo cargar el asistente"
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
          v-if="store.declarationsError"
          color="error"
          variant="soft"
          icon="i-lucide-alert-circle"
          title="No se pudo cargar la declaración"
          :description="store.declarationsError"
        />

        <UAlert
          v-if="readOnly && declaration"
          color="neutral"
          variant="soft"
          icon="i-lucide-lock"
          :title="`Declaración ${declarationStatusLabel(declaration.status)} · versión ${declaration.version}`"
          description="Esta declaración ya está cerrada: se consulta como quedó guardada. Para corregirla hay que generar una versión nueva."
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

        <UStepper
          v-model="step"
          :items="stepperItems"
          :orientation="isCompact ? 'vertical' : 'horizontal'"
          linear
          size="sm"
          class="rounded-lg border border-default bg-elevated/50 p-4"
        />

        <!-- Paso 1: período fiscal -->
        <section
          v-show="step === 'period'"
          class="space-y-4 rounded-lg border border-default bg-elevated/50 p-4"
        >
          <div>
            <h2 class="text-sm font-medium text-highlighted">
              Período fiscal
            </h2>
            <p class="mt-0.5 text-xs text-muted">
              La periodicidad del IVA se configura en el perfil del contribuyente (mensual o semestral).
              El rango de los comprobantes se deriva de esta selección.
            </p>
          </div>

          <div class="grid gap-3 sm:grid-cols-3">
            <UFormField
              label="Periodicidad"
              name="period_kind"
            >
              <USelect
                v-model="periodKindValue"
                :items="kindItems"
                :disabled="readOnly || kindItems.length <= 1"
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
                :items="yearItems"
                :disabled="readOnly"
                color="neutral"
                variant="outline"
                size="md"
                class="w-full"
              />
            </UFormField>

            <UFormField
              label="Período"
              name="month"
            >
              <USelect
                v-model="monthValue"
                :items="monthItems"
                :disabled="readOnly"
                color="neutral"
                variant="outline"
                size="md"
                class="w-full"
              />
            </UFormField>
          </div>

          <div class="rounded-md border border-default bg-elevated px-3 py-2 text-xs text-muted">
            <p class="text-2xs font-medium uppercase tracking-wider text-dimmed">
              Período seleccionado
            </p>
            <p class="mt-1">
              <span class="font-medium text-highlighted">{{ period?.period_label ?? '—' }}</span>
              <span v-if="period"> · {{ period.from }} a {{ period.to }}</span>
            </p>
            <p class="mt-1">
              {{ periodKindLabel(store.periodKind) }} · {{ draft?.company.legal_name ?? '—' }}
            </p>
            <p
              v-if="period && !periodReady"
              class="mt-1 text-warning"
            >
              {{ period.has_period
                ? 'El período todavía no tiene los comprobantes agregados.'
                : 'El período aún no existe en la plataforma.' }}
              Usa «Recalcular agregados» para consolidar los comprobantes de este rango.
            </p>
          </div>

          <UAlert
            v-if="period && !periodReady && !readOnly"
            color="warning"
            variant="soft"
            icon="i-lucide-refresh-cw"
            title="Período pendiente de agregación"
            description="El asistente necesita los comprobantes del período consolidados antes de continuar."
          >
            <template #actions>
              <UButton
                color="warning"
                variant="soft"
                size="xs"
                icon="i-lucide-refresh-cw"
                label="Recalcular agregados"
                :loading="store.recomputing"
                @click="recomputePeriod"
              />
            </template>
          </UAlert>

          <UAlert
            v-if="periodError"
            color="warning"
            variant="soft"
            icon="i-lucide-triangle-alert"
            title="Período incompleto"
            :description="periodError"
          />
        </section>

        <!-- Paso 2: cuestionario -->
        <section
          v-show="step === 'questions'"
          class="space-y-4 rounded-lg border border-default bg-elevated/50 p-4"
        >
          <div>
            <h2 class="text-sm font-medium text-highlighted">
              Preguntas del período
            </h2>
            <p class="mt-0.5 text-xs text-muted">
              Las preguntas 1 a 1.6 se determinan automáticamente con los comprobantes del período;
              las de criterio (1.7 y 1.8) nacen en «No» y puedes cambiarlas.
            </p>
          </div>

          <div class="space-y-3">
            <article
              v-for="question in orderedQuestions"
              v-show="isQuestionVisible(question)"
              :key="question.key"
              class="rounded-md border border-default bg-elevated/60 px-3 py-2"
              :class="question.depth > 0 ? 'ml-6 border-l-2 border-l-primary/30' : ''"
              :style="{ marginLeft: question.depth > 0 ? `${(question.depth - 1) * 1.5}rem` : undefined }"
              :data-question="question.key"
              :data-depth="question.depth"
            >
              <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                <div class="min-w-0">
                  <p class="text-xs font-medium text-highlighted">
                    {{ questionNumber(question) }}. {{ question.label }}
                    <span
                      v-if="question.mandatory"
                      class="text-error"
                    >*</span>
                  </p>
                  <p class="mt-0.5 text-2xs text-muted">
                    {{ question.help }}
                  </p>
                </div>
                <div class="flex shrink-0 flex-wrap items-center justify-end gap-2 sm:w-56">
                  <UBadge
                    v-if="!question.editable"
                    color="neutral"
                    variant="subtle"
                    size="sm"
                    class="shrink-0"
                  >
                    {{ question.answer === true ? 'Sí' : 'No' }} · automática
                  </UBadge>
                  <template v-else>
                    <UBadge
                      v-if="question.suggested"
                      color="info"
                      variant="subtle"
                      size="sm"
                      class="shrink-0"
                    >
                      Automática: {{ question.suggestion ? 'Sí' : 'No' }}
                    </UBadge>
                    <USwitch
                      :model-value="answers[question.key] === true"
                      :disabled="readOnly"
                      color="primary"
                      size="md"
                      class="shrink-0"
                      :label="answerLabel(question.key)"
                      @update:model-value="setAnswer(question.key, $event === true)"
                    />
                  </template>
                </div>
              </div>
            </article>
          </div>

          <UAlert
            v-if="profileError"
            color="error"
            variant="soft"
            icon="i-lucide-triangle-alert"
            title="Cuestionario incompleto"
            :description="profileError"
          />

          <p
            v-if="!readOnly && missingMandatory"
            class="text-2xs text-warning"
          >
            Responde las preguntas obligatorias (marcadas con *) para continuar.
          </p>

          <p
            v-if="!readOnly && profile?.confirmed"
            class="text-2xs text-muted"
          >
            Al cambiar una respuesta debes guardar el cuestionario otra vez antes de ver el formulario.
          </p>
        </section>

        <!-- Paso 3: formulario por acordeones -->
        <section
          v-show="step === 'form'"
          class="space-y-3"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h2 class="text-sm font-medium text-highlighted">
                Formulario del 104
              </h2>
              <p class="mt-0.5 text-xs text-muted">
                {{ period?.period_label }} · casilleros que aplican al perfil del período.
              </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <UButton
                v-if="!readOnly"
                color="neutral"
                variant="outline"
                size="sm"
                icon="i-lucide-refresh-cw"
                label="Recalcular agregados"
                :loading="store.recomputing"
                @click="recomputePeriod"
              />
              <UBadge
                :color="profile?.confirmed ? 'success' : 'warning'"
                variant="subtle"
                size="sm"
              >
                {{ profile?.confirmed ? 'Cuestionario confirmado' : 'Cuestionario pendiente' }}
              </UBadge>
            </div>
          </div>

          <Form104OfficialGrid
            :layout="store.layout"
            :lines="store.lines"
            :loading="store.loading"
            :editable="!readOnly && draft?.status.editable === true"
            @override="onOverride"
            @clear-override="onClearOverride"
          />
        </section>

        <!-- Paso 4: resumen y guardado -->
        <section
          v-show="step === 'summary'"
          class="space-y-4 rounded-lg border border-default bg-elevated/50 p-4"
        >
          <div>
            <h2 class="text-sm font-medium text-highlighted">
              Resumen y guardado
            </h2>
            <p class="mt-0.5 text-xs text-muted">
              «Borrador» se puede seguir editando. «Definitiva» aprueba y bloquea la declaración:
              un cambio posterior exige una versión nueva.
            </p>
          </div>

          <dl class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <div
              v-for="row in summary"
              :key="row.field"
              class="rounded-md border border-default bg-elevated/60 px-3 py-2"
            >
              <dt class="text-2xs uppercase tracking-wider text-dimmed">
                {{ row.label }} · {{ row.field }}
              </dt>
              <dd class="mt-1 font-mono text-sm font-semibold tabular-nums text-highlighted">
                {{ row.line.value_cents === null ? '—' : formatCents(row.line.value_cents) }}
              </dd>
            </div>
          </dl>

          <div class="rounded-md bg-elevated px-3 py-2 text-xs text-muted">
            <p>
              Estado actual:
              <span class="font-medium text-highlighted">{{ statusLabel }}</span>
              <span v-if="declaration"> · versión {{ declaration.version }}</span>
            </p>
            <p class="mt-1">
              Cuestionario:
              <span class="font-medium text-highlighted">
                {{ profile?.confirmed ? `confirmado por ${profile.confirmed_by ?? 'el contribuyente'}` : 'sin confirmar' }}
              </span>
            </p>
          </div>

          <div
            v-if="readOnly && declaration && declaration.history.length > 0"
            class="rounded-md border border-default bg-elevated/60 px-3 py-2 text-xs text-muted"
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
                <span class="font-medium text-highlighted">{{ declarationStatusLabel(event.to_status) }}</span>
                <span v-if="event.created_at">· {{ new Date(event.created_at).toLocaleDateString('es-EC') }}</span>
                <span v-if="event.user_name">· {{ event.user_name }}</span>
                <span v-if="event.reason">· {{ event.reason }}</span>
              </li>
            </ul>
          </div>

          <UFormField
            v-if="requiresReason"
            label="Motivo del cambio"
            help="Obligatorio porque la declaración anterior ya está cerrada."
          >
            <UInput
              v-model="changeReason"
              class="w-full"
              placeholder="Ej.: se corrigió una retención del período"
              maxlength="500"
            />
          </UFormField>

          <UAlert
            v-if="store.saveError"
            color="error"
            variant="soft"
            icon="i-lucide-triangle-alert"
            title="No se pudo guardar la declaración"
            :description="store.saveError"
          />

          <UAlert
            v-if="store.lifecycleError"
            color="error"
            variant="soft"
            icon="i-lucide-triangle-alert"
            title="No se pudo completar la operación"
            :description="store.lifecycleError"
          />

          <Form104CoveragePanel
            :coverage="readOnly ? store.declarationCoverage : store.coverage"
            :loading="store.coverageLoading"
            :error="store.coverageError"
            :title="readOnly ? 'Cobertura de la declaración guardada' : 'Diagnóstico de cobertura del borrador'"
            @retry="loadCoverage"
          />
        </section>

        <!-- Controles del asistente: siempre visibles y con el avance bloqueado -->
        <div class="flex flex-wrap items-center justify-between gap-2">
          <UButton
            color="neutral"
            variant="outline"
            size="sm"
            icon="i-lucide-arrow-left"
            label="Atrás"
            :disabled="previousKey === null || nextLoading"
            @click="goBack"
          />

          <div class="flex flex-wrap items-center gap-2">
            <UButton
              v-if="nextKey !== null"
              color="primary"
              size="sm"
              icon="i-lucide-arrow-right"
              :label="nextLabel"
              :loading="nextLoading"
              :disabled="!canGoNext"
              @click="goNext"
            />

            <template v-if="step === 'summary' && !readOnly">
              <UButton
                color="neutral"
                variant="outline"
                size="sm"
                icon="i-lucide-save"
                label="Guardar borrador"
                :loading="store.saving"
                :disabled="!canSave"
                @click="saveDraft"
              />
              <UButton
                color="primary"
                size="sm"
                icon="i-lucide-file-check-2"
                label="Guardar definitiva"
                :loading="store.finalizing"
                :disabled="!canSave || profile?.requires_answers === true"
                @click="saveDefinitive"
              />
            </template>

            <UButton
              v-if="step === 'summary' && readOnly"
              color="neutral"
              variant="outline"
              size="sm"
              icon="i-lucide-arrow-left"
              label="Volver a declaraciones"
              @click="backToList"
            />
          </div>
        </div>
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
          <p class="font-mono text-sm font-semibold tabular-nums text-highlighted">
            {{ overrideLine.value_cents === null ? '—' : (overrideLine.value_cents / 100).toFixed(2) }}
          </p>

          <UFormField
            label="Motivo (obligatorio)"
            help="Queda en la declaración y en la traza de auditoría."
          >
            <UTextarea
              v-model="overrideReason"
              :rows="3"
              class="w-full"
              maxlength="500"
              placeholder="Ej.: cifra confirmada con el contribuyente"
            />
          </UFormField>

          <p
            v-if="overrideError"
            class="text-xs text-error"
          >
            {{ overrideError }}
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
            :disabled="overrideReason.trim() === ''"
            label="Confirmar cifra"
            @click="confirmOverride"
          />
        </div>
      </template>
    </UModal>
  </AppShell>
</template>
