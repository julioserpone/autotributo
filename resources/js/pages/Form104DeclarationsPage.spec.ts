import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import Form104DeclarationsPage from '@/pages/Form104DeclarationsPage.vue';
import { useForm104Store, type Form104DeclarationSummary } from '@/stores/form104';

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
                name: 'form-104-declaration',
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

        expect(router.currentRoute.value.name).toBe('form-104-declaration');
        expect(router.currentRoute.value.params.declarationId).toBe('12');
        expect(router.currentRoute.value.query.mode).toBe('view');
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
});
