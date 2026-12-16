import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import FiscalSignoffsPage from '@/pages/FiscalSignoffsPage.vue';

const stages = [
    {
        key: 'iva-and-retention-catalogs',
        version: 1,
        title: 'Catálogos de tarifas y retenciones',
        summary: 'Validar vigencias.',
        references: ['FiscalCatalogData.php'],
        source_files: [
            {
                id: 'fiscal-catalog-data',
                label: 'FiscalCatalogData.php',
                language: 'php',
                description: 'Catálogo',
            },
        ],
        fingerprint: 'fingerprint-1',
        status: 'pending',
        latest_review: null,
        history: [],
    },
    {
        key: 'ats-iva-nature-mapping',
        version: 1,
        title: 'Naturaleza IVA por código ATS',
        summary: 'Validar la relación entre códigos y naturaleza.',
        references: ['Ficha Técnica ATS'],
        source_files: [
            {
                id: 'fiscal-catalog-data',
                label: 'FiscalCatalogData.php',
                language: 'php',
                description: 'Catálogo',
            },
        ],
        fingerprint: 'fingerprint-2',
        status: 'approved',
        latest_review: {
            stage_key: 'ats-iva-nature-mapping',
            stage_version: 1,
            stage_fingerprint: 'fingerprint-2',
            decision: 'approved',
            comments: 'Revisado.',
            reviewed_by: { name: 'Contadora' },
            reviewed_at: '2026-11-25T18:00:00+00:00',
        },
        history: [],
    },
];

const store = {
    stages,
    loading: false,
    savingStage: null as string | null,
    error: null as string | null,
    fetchStages: vi.fn(),
    review: vi.fn(),
};

const authStore = {
    user: { memberships: [{ tenant_id: 1, role: 'accountant' }] },
};

// La guía por etapa se importa en la página; se aísla con un doble corto para no
// atar la prueba al texto fiscal completo.
const guidance = vi.hoisted(() => ({
    'iva-and-retention-catalogs': { evidenceGap: 'Compara la tabla de IVA con la Circular SRI 25-00006.' },
    'ats-iva-nature-mapping': { evidenceGap: 'Falta la captura de naturaleza IVA por línea.' },
}));

vi.mock('@/lib/fiscalSignoffGuidance', () => ({
    fiscalSignoffGuidance: guidance,
}));

vi.mock('@/stores/fiscalSignoffs', () => ({
    useFiscalSignoffStore: () => store,
}));

vi.mock('@/stores/auth', () => ({
    useAuthStore: () => authStore,
}));

vi.mock('@/nuxt/ui/composables/useToast', () => ({
    useToast: () => ({ add: vi.fn() }),
}));

async function mountPage(firstStageStatus: 'pending' | 'approved' | null = 'pending') {
    store.stages = firstStageStatus === null
        ? []
        : stages.map((stage, index) => (index === 0 ? { ...stage, status: firstStageStatus } : stage));

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            {
                path: '/fiscal-signoffs',
                name: 'fiscal-signoffs',
                component: FiscalSignoffsPage,
            },
        ],
    });

    return router.push('/fiscal-signoffs').then(() =>
        mount(FiscalSignoffsPage, {
            global: {
                plugins: [router],
                stubs: {
                    AppShell: { template: '<div><slot /></div>' },
                    AppPage: {
                        props: ['title', 'description'],
                        template: '<main><h1>{{ title }}</h1><p>{{ description }}</p><slot /></main>',
                    },
                    FiscalSignoffGuideModal: {
                        props: ['open', 'stage'],
                        template: '<div v-if="open" role="dialog">{{ stage?.title ?? "Guía general" }}</div>',
                    },
                },
            },
        }),
    );
}

describe('FiscalSignoffsPage', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        store.stages = stages;
        store.loading = false;
        store.savingStage = null;
        store.error = null;
        authStore.user.memberships[0]!.role = 'accountant';
    });

    it('muestra las etapas, la evidencia pendiente y bloquea OK sin observaciones', async () => {
        const wrapper = await mountPage();

        expect(wrapper.text()).toContain('Validación contable');
        expect(wrapper.text()).toContain('Naturaleza IVA por código ATS');
        expect(wrapper.text()).toContain('Aprobado');
        expect(wrapper.text()).toContain('Revisado.');
        expect(wrapper.text()).toContain('no constituye una firma electrónica');
        expect(wrapper.text()).toContain('Abrir guía paso a paso');
        expect(wrapper.text()).toContain('Qué debo revisar');
        expect(wrapper.text()).toContain('Puedes arrastrar la esquina inferior derecha');
        expect(wrapper.text()).toContain('Dar OK');
        expect(wrapper.text()).toContain('Solicitar cambios');
        expect(wrapper.text()).toContain('Evidencia que debes revisar');
        const approveButton = wrapper.findAll('button').find((button) => button.text() === 'Dar OK');
        expect(approveButton?.attributes('disabled')).toBeDefined();
        expect(wrapper.text()).not.toContain('FiscalCatalogData.php');
        expect(wrapper.find('textarea').classes()).toContain('resize');

        const stageGuideButton = wrapper.findAll('button').find((button) => button.text() === 'Qué debo revisar');
        expect(stageGuideButton).toBeDefined();
        await stageGuideButton?.trigger('click');
        expect(wrapper.text()).toContain('Catálogos de tarifas y retenciones');

        await wrapper
            .find('textarea')
            .setValue('Contrasté la tabla de IVA con la Ficha Técnica y concilié los casilleros 401/411/421.');
        expect(approveButton?.attributes('disabled')).toBeUndefined();
    });

    it('oculta las acciones para roles que solo pueden consultar', async () => {
        authStore.user.memberships[0]!.role = 'viewer';

        const wrapper = await mountPage();

        expect(wrapper.text()).toContain('Tu rol puede consultar las validaciones');
        expect(wrapper.text()).not.toContain('Dar OK');
    });

    it('presenta los estados de carga y error', async () => {
        store.loading = true;

        const loadingWrapper = await mountPage(null);
        expect(loadingWrapper.text()).toContain('Cargando etapas de validación');

        store.loading = false;
        store.error = 'No se pudieron cargar las validaciones.';

        const errorWrapper = await mountPage();
        expect(errorWrapper.text()).toContain('No se pudieron cargar las validaciones.');
        expect(errorWrapper.text()).toContain('Reintentar');
    });

    it('oculta las acciones y el campo de observaciones en etapas ya aprobadas', async () => {
        const wrapper = await mountPage('approved');

        expect(wrapper.text()).toContain('Naturaleza IVA por código ATS');
        expect(wrapper.text()).not.toContain('Dar OK');
        expect(wrapper.text()).not.toContain('Solicitar cambios');
        expect(wrapper.find('textarea').exists()).toBe(false);
        expect(wrapper.text()).toContain('Esta etapa ya está aprobada en su versión vigente');
    });

    it('filtra las etapas al pulsar las tarjetas de estado y permite quitar el filtro', async () => {
        const wrapper = await mountPage();

        expect(wrapper.text()).toContain('Catálogos de tarifas y retenciones');
        expect(wrapper.text()).toContain('Naturaleza IVA por código ATS');

        await wrapper.find('[data-filter="approved"]').trigger('click');
        expect(wrapper.text()).toContain('Naturaleza IVA por código ATS');
        expect(wrapper.text()).not.toContain('Catálogos de tarifas y retenciones');

        await wrapper.find('[data-filter="approved"]').trigger('click');
        expect(wrapper.text()).toContain('Catálogos de tarifas y retenciones');

        await wrapper.find('[data-filter="pending"]').trigger('click');
        expect(wrapper.text()).toContain('Catálogos de tarifas y retenciones');
        expect(wrapper.text()).not.toContain('Naturaleza IVA por código ATS');

        await wrapper.find('[data-filter="changes_requested"]').trigger('click');
        expect(wrapper.text()).toContain('No hay etapas que requieren cambios.');
    });
});
