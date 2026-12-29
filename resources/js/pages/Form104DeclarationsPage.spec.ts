import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { downloadFromUrl } from '@/lib/download';
import Form104DeclarationsPage from '@/pages/Form104DeclarationsPage.vue';
import { useAuthStore } from '@/stores/auth';
import { useForm104Store, type Form104DeclarationSummary } from '@/stores/form104';

vi.mock('@/lib/download', () => ({ downloadFromUrl: vi.fn() }));

const mockedDownloadFromUrl = vi.mocked(downloadFromUrl);

const flags = {
    loaded: true,
    loading: false,
    hasCompany: false,
    activeCompany: null as { id: string; legal_name: string } | null,
};

const companyStoreMock = {
    get loaded() {
        return flags.loaded;
    },
    get loading() {
        return flags.loading;
    },
    get hasCompany() {
        return flags.hasCompany;
    },
    get activeCompany() {
        return flags.activeCompany;
    },
    fetchCompanies: vi.fn(async () => undefined),
};

vi.mock('@/stores/company', () => ({
    useCompanyStore: () => companyStoreMock,
}));

const summary = (
    overrides: Partial<Form104DeclarationSummary> = {},
): Form104DeclarationSummary => ({
    id: 12,
    year: 2026,
    month: 9,
    period_kind: 'monthly',
    period_label: 'Septiembre 2026',
    version: 1,
    status: 'draft',
    status_label: 'Borrador',
    editable: true,
    tax_caused_cents: 15_000,
    total_cents: 15_000,
    checksum: 'a'.repeat(64),
    created_at: '2026-12-13T10:00:00Z',
    updated_at: '2026-12-13T10:00:00Z',
    approved_at: null,
    filed_at: null,
    filed_reference: null,
    ...overrides,
});

function buildRouter() {
    const Empty = { template: '<div />' };

    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/declarations/104', name: 'form-104', component: Empty },
            { path: '/declarations/104/nueva', name: 'form-104-new', component: Empty },
            {
                path: '/declarations/104/declaracion/:declarationId',
                name: 'form-104-declaration-view',
                component: Empty,
            },
            {
                path: '/declarations/104/borrador/:declarationId',
                name: 'form-104-declaration-edit',
                component: Empty,
            },
            { path: '/declarations/104/datos', name: 'form-104-data', component: Empty },
        ],
    });
}

function mountPage(router: ReturnType<typeof buildRouter>, pinia: ReturnType<typeof createPinia>) {
    return mount(Form104DeclarationsPage, {
        global: {
            plugins: [pinia, router],
            stubs: { AppSidebar: true, UDashboardSearch: true },
        },
    });
}

function buttonWithText(wrapper: ReturnType<typeof mountPage>, text: string) {
    const button = wrapper.findAll('button').find((candidate) => candidate.text().includes(text));

    if (button === undefined) {
        throw new Error(`No se encontró el botón «${text}».`);
    }

    return button;
}

describe('Form104DeclarationsPage', () => {
    let pinia: ReturnType<typeof createPinia>;

    beforeEach(() => {
        pinia = createPinia();
        setActivePinia(pinia);
        flags.loaded = true;
        flags.loading = false;
        flags.hasCompany = false;
        flags.activeCompany = null;
        useAuthStore().user = null;
        mockedDownloadFromUrl.mockReset();
    });

    it('muestra el estado vacío cuando no hay contribuyentes', async () => {
        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(wrapper.text()).toContain('Sin un contribuyente activo no hay declaraciones');
    });

    it('lista las declaraciones previas y ofrece ver y editar el borrador', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };

        const store = useForm104Store();
        store.declarations = [summary()];
        store.declarationsMeta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };
        const fetchDeclarations = vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(fetchDeclarations).toHaveBeenCalledWith('company-1', 1);
        expect(wrapper.text()).toContain('Septiembre 2026');
        expect(wrapper.text()).toContain('Borrador');
        expect(wrapper.text()).toContain('$150.00');

        await buttonWithText(wrapper, 'Ver').trigger('click');
        await flushPromises();

        // Un borrador se consulta en el asistente (modo consulta), no en la vista de lectura.
        expect(router.currentRoute.value.name).toBe('form-104-declaration-edit');
        expect(router.currentRoute.value.params.declarationId).toBe('12');
        expect(router.currentRoute.value.query.mode).toBe('view');
    });

    it('abre una declaración cerrada en la vista de lectura del formulario', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };

        const store = useForm104Store();
        store.declarations = [
            summary({ id: 13, status: 'approved', status_label: 'Aprobada', editable: false }),
        ];
        store.declarationsMeta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };
        vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        await buttonWithText(wrapper, 'Ver').trigger('click');
        await flushPromises();

        expect(router.currentRoute.value.name).toBe('form-104-declaration-view');
        expect(router.currentRoute.value.params.declarationId).toBe('13');
    });

    it('oculta editar cuando la declaración es definitiva', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };

        const store = useForm104Store();
        store.declarations = [
            summary({ id: 13, status: 'approved', status_label: 'Aprobada', editable: false }),
        ];
        store.declarationsMeta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };
        vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(wrapper.text()).toContain('Aprobada');
        expect(wrapper.findAll('button').some((button) => button.text() === 'Editar')).toBe(false);
    });

    it('aplica los filtros y avisa cuando no hay coincidencias', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };

        const store = useForm104Store();
        const fetchDeclarations = vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        fetchDeclarations.mockClear();

        await wrapper.find('input[name="search"]').setValue('2025');
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(store.declarationFilters.search).toBe('2025');
        expect(fetchDeclarations).toHaveBeenCalledWith('company-1', 1);
        expect(wrapper.text()).toContain('No hay declaraciones que coincidan con los filtros');
    });

    it('exporta el PDF de una declaración y descarga la URL firmada', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };
        useAuthStore().user = {
            id: 1,
            name: 'María Contadora',
            email: 'maria@autotributo.test',
            memberships: [{ tenant_id: 1, role: 'accountant' }],
        };

        const store = useForm104Store();
        store.declarations = [summary({ id: 12 })];
        store.declarationsMeta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };
        vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);
        const requestExport = vi.spyOn(store, 'requestDeclarationExport').mockResolvedValue({
            id: 'exp-1',
            declaration_id: 12,
            type: 'declaration_pdf',
            format: 'pdf',
            status: 'completed',
            filename: '104-1790016919001-2026-09-v1.pdf',
            mime_type: 'application/pdf',
            size: 1234,
            checksum: 'a'.repeat(64),
            error: null,
            expired: false,
            expires_at: '2026-12-29T10:30:00Z',
            download_url: 'http://localhost/api/v1/exports/exp-1/download?signature=abc',
            created_at: '2026-12-29T10:00:00Z',
            updated_at: '2026-12-29T10:00:00Z',
            completed_at: '2026-12-29T10:00:05Z',
        });

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        await buttonWithText(wrapper, 'PDF').trigger('click');
        await flushPromises();

        expect(requestExport).toHaveBeenCalledWith('company-1', 12, 'pdf');
        expect(mockedDownloadFromUrl).toHaveBeenCalledWith(
            'http://localhost/api/v1/exports/exp-1/download?signature=abc',
            '104-1790016919001-2026-09-v1.pdf',
        );
    });

    it.each(['viewer', 'assistant'])('oculta exportar para el rol %s', async (role) => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };
        useAuthStore().user = {
            id: 2,
            name: 'Usuario de consulta',
            email: 'consulta@autotributo.test',
            memberships: [{ tenant_id: 1, role }],
        };

        const store = useForm104Store();
        store.declarations = [summary({ id: 12 })];
        store.declarationsMeta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };
        vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        const labels = wrapper.findAll('button').map((button) => button.text());

        expect(labels).not.toContain('PDF');
        expect(labels).not.toContain('Excel');
    });

    it('muestra el error de exportación y permite cerrarlo', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };
        useAuthStore().user = {
            id: 1,
            name: 'María Contadora',
            email: 'maria@autotributo.test',
            memberships: [{ tenant_id: 1, role: 'owner' }],
        };

        const store = useForm104Store();
        store.declarations = [summary({ id: 12 })];
        store.declarationsMeta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };
        store.exportError = 'La exportación expiró. Solicita una nueva descarga.';
        vi.spyOn(store, 'fetchDeclarations').mockResolvedValue(undefined);

        const router = buildRouter();
        await router.push('/declarations/104');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(wrapper.text()).toContain('No se pudo exportar la declaración');
        expect(wrapper.text()).toContain('La exportación expiró. Solicita una nueva descarga.');

        await buttonWithText(wrapper, 'Cerrar').trigger('click');
        await flushPromises();

        expect(store.exportError).toBeNull();
    });
});
