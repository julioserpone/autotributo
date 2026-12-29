import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { downloadFromUrl } from '@/lib/download';
import Form104DeclarationViewPage from '@/pages/Form104DeclarationViewPage.vue';
import { useAuthStore } from '@/stores/auth';
import { useForm104Store, type Form104Declaration } from '@/stores/form104';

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

function line(field: string, overrides: Record<string, unknown> = {}) {
    return {
        field,
        line_code: field,
        section: 'ventas',
        group: 'ventas',
        block: 'resumen',
        column: 'bruto',
        span: 1,
        row: 1,
        visible: true,
        label: `Casillero ${field}`,
        data_type: 'amount',
        is_required: true,
        value_cents: 100_000,
        amount_cents: 100_000,
        base_cents: null,
        rate: null,
        applies_to: 'ventas',
        sources: [],
        requires_signoff: false,
        unavailable: false,
        manual: false,
        overridden: false,
        override_reason: null,
        override: null,
        note: null,
        readonly: false,
        ...overrides,
    };
}

function draft(overrides: Record<string, unknown> = {}) {
    return {
        company: {
            public_id: 'company-1',
            legal_name: 'ACME C.A.',
            ruc: '1793212211001',
        },
        period: {
            form_code: '104',
            resolution: 'NAC-DGERCGC16-00000210',
            year: 2026,
            month: 9,
            period_kind: 'monthly',
            period_label: 'Septiembre 2026',
            period_number: 9,
            from: '2026-09-01',
            to: '2026-09-30',
            ruleset: 'FORM_104_V2025_02_CURRENT',
            ruleset_label: 'Vigente desde 2025-02',
            status: 'closed',
            locked_at: '2026-12-13T10:00:00Z',
            computed_at: null,
            has_period: true,
            aggregation_status: 'completed',
            aggregation_error: null,
            aggregated_at: null,
        },
        status: {
            draft: false,
            editable: false,
            source: 'period_aggregates',
            requires_signoff: true,
            overrides_count: 0,
            notice: 'Declaración cerrada.',
        },
        lines: [
            line('401', { label: 'Ventas locales gravadas' }),
            line('601', { label: 'Impuesto causado', value_cents: 15_000 }),
            line('902', { label: 'Total impuesto a pagar', value_cents: 15_000 }),
        ],
        proportionality: {
            sales_zero: 0,
            sales_general: 100_000,
            proportionality_factor: null,
            proportionality_complement: null,
            purchases_common_tax_to_credit: null,
        },
        previous_periods: [],
        findings: [],
        profile: {
            period_kind: 'monthly',
            period_label: 'Septiembre 2026',
            year: 2026,
            month: 9,
            source: 'derived',
            confirmed: true,
            confirmed_at: '2026-12-13T09:00:00Z',
            confirmed_by: 'Contadora',
            requires_answers: false,
            answers: {},
            questions: [],
        },
        official_form: {
            form_code: '104',
            resolution: 'NAC-DGERCGC16-00000210',
            groups: [],
            layout: [
                {
                    key: 'ventas',
                    title: 'Ventas',
                    note: null,
                    visibility: null,
                    blocks: [
                        {
                            key: 'resumen',
                            title: 'RESUMEN DE VENTAS',
                            kind: 'single',
                            columns: [{ key: 'value', label: '', subtitle: null }],
                            rows: [
                                {
                                    key: 'ventas_gravadas',
                                    label: 'Ventas locales gravadas',
                                    cells: ['401'],
                                    style: 'normal',
                                    hint: null,
                                    bold: false,
                                    suggested: false,
                                    indent: false,
                                    muted: false,
                                    hidden_unless_visible: false,
                                },
                                {
                                    key: 'impuesto_causado',
                                    label: 'Impuesto causado',
                                    cells: ['601'],
                                    style: 'normal',
                                    hint: null,
                                    bold: false,
                                    suggested: false,
                                    indent: false,
                                    muted: false,
                                    hidden_unless_visible: false,
                                },
                                {
                                    key: 'total_pagar',
                                    label: 'Total impuesto a pagar',
                                    cells: ['902'],
                                    style: 'total',
                                    hint: null,
                                    bold: true,
                                    suggested: false,
                                    indent: false,
                                    muted: false,
                                    hidden_unless_visible: false,
                                },
                            ],
                        },
                    ],
                },
            ],
            sections: [{ key: 'ventas', title: 'Resumen de ventas' }],
        },
        ...overrides,
    };
}

function savedDeclaration(overrides: Partial<Form104Declaration> = {}): Form104Declaration {
    return {
        id: 12,
        form_code: '104',
        year: 2026,
        month: 9,
        period_kind: 'monthly',
        period_label: 'Septiembre 2026',
        version: 1,
        status: 'approved',
        status_label: 'Aprobada',
        checksum: 'a'.repeat(64),
        supersedes_id: null,
        approved_at: '2026-12-13T10:00:00Z',
        filed_at: null,
        filed_reference: null,
        locked_at: '2026-12-13T10:00:00Z',
        created_at: '2026-12-13T10:00:00Z',
        updated_at: '2026-12-13T10:00:00Z',
        history: [
            {
                from_status: 'draft',
                to_status: 'approved',
                reason: null,
                user_name: 'Contadora',
                created_at: '2026-12-13T10:00:00Z',
            },
        ],
        payload: draft() as never,
        ...overrides,
    };
}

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
                component: Form104DeclarationViewPage,
            },
            {
                path: '/declarations/104/borrador/:declarationId',
                name: 'form-104-declaration-edit',
                component: Empty,
            },
        ],
    });
}

function buttonWithText(wrapper: ReturnType<typeof mountPage>, text: string) {
    const button = wrapper.findAll('button').find((candidate) => candidate.text().includes(text));

    if (button === undefined) {
        throw new Error(`No se encontró el botón «${text}».`);
    }

    return button;
}

function exportResult(overrides: Record<string, unknown> = {}) {
    return {
        id: 'exp-1',
        declaration_id: 12,
        type: 'declaration_pdf',
        format: 'pdf',
        status: 'completed',
        filename: '104-1793212211001-2026-09-v1.pdf',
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
        ...overrides,
    };
}

function mountPage(
    router: ReturnType<typeof buildRouter>,
    pinia: ReturnType<typeof createPinia>,
) {
    return mount(Form104DeclarationViewPage, {
        global: {
            plugins: [pinia, router],
            stubs: { AppSidebar: true, UDashboardSearch: true },
        },
    });
}

describe('Form104DeclarationViewPage', () => {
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

    it('muestra el estado vacío cuando no hay contribuyente activo', async () => {
        const router = buildRouter();
        await router.push('/declarations/104/declaracion/12');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(wrapper.text()).toContain('Sin un contribuyente activo');
    });

    it('muestra la declaración cerrada con la réplica del formulario en modo lectura', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };

        const store = useForm104Store();
        const saved = savedDeclaration();
        store.declaration = saved;
        const fetchDeclarationById = vi
            .spyOn(store, 'fetchDeclarationById')
            .mockResolvedValue(saved);

        const router = buildRouter();
        await router.push('/declarations/104/declaracion/12');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(fetchDeclarationById).toHaveBeenCalledWith('company-1', 12);
        expect(wrapper.text()).toContain('Declaración Aprobada');
        expect(wrapper.text()).toContain('ACME C.A.');
        expect(wrapper.text()).toContain('RUC 1793212211001');
        expect(wrapper.text()).toContain('Septiembre 2026');
        expect(wrapper.text()).toContain('Formulario del 104');
        expect(wrapper.text()).toContain('Ventas locales gravadas');
        expect(wrapper.text()).toContain('150.00');
        expect(wrapper.text()).toContain('Historial');

        // Sin asistente: no hay stepper ni botones de avance o guardado.
        expect(wrapper.text()).not.toContain('Período fiscal');
        expect(wrapper.text()).not.toContain('Preguntas del período');
        expect(wrapper.text()).not.toContain('Resumen y guardado');
        expect(wrapper.text()).not.toContain('Guardar definitiva');
        expect(wrapper.text()).not.toContain('Continuar');

        // La grilla está en modo lectura: no se ofrece editar ni confirmar casilleros.
        expect(wrapper.findAll('button[aria-label*="Confirmar el casillero"]')).toHaveLength(0);
        expect(wrapper.findAll('button[aria-label*="Editar cifra"]')).toHaveLength(0);
    });

    it('redirige un borrador al asistente', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };

        const store = useForm104Store();
        const draftDeclaration = savedDeclaration({ status: 'draft', status_label: 'Borrador' });
        store.declaration = draftDeclaration;
        vi.spyOn(store, 'fetchDeclarationById').mockResolvedValue(draftDeclaration);

        const router = buildRouter();
        await router.push('/declarations/104/declaracion/12');
        await router.isReady();

        mountPage(router, pinia);
        await flushPromises();

        expect(router.currentRoute.value.name).toBe('form-104-declaration-edit');
        expect(router.currentRoute.value.params.declarationId).toBe('12');
    });

    it('exporta a PDF y Excel la declaración cerrada y descarga la URL firmada', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };
        useAuthStore().user = {
            id: 1,
            name: 'María Contadora',
            email: 'maria@autotributo.test',
            memberships: [{ tenant_id: 1, role: 'accountant' }],
        };

        const store = useForm104Store();
        const saved = savedDeclaration();
        store.declaration = saved;
        vi.spyOn(store, 'fetchDeclarationById').mockResolvedValue(saved);
        const requestExport = vi
            .spyOn(store, 'requestDeclarationExport')
            .mockResolvedValue(exportResult() as never);

        const router = buildRouter();
        await router.push('/declarations/104/declaracion/12');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        await buttonWithText(wrapper, 'PDF').trigger('click');
        await flushPromises();

        expect(requestExport).toHaveBeenCalledWith('company-1', 12, 'pdf');
        expect(mockedDownloadFromUrl).toHaveBeenCalledWith(
            'http://localhost/api/v1/exports/exp-1/download?signature=abc',
            '104-1793212211001-2026-09-v1.pdf',
        );

        requestExport.mockResolvedValueOnce(exportResult({
            format: 'xlsx',
            filename: '104-1793212211001-2026-09-v1.xlsx',
            download_url: 'http://localhost/api/v1/exports/exp-2/download?signature=def',
        }) as never);

        await buttonWithText(wrapper, 'Excel').trigger('click');
        await flushPromises();

        expect(requestExport).toHaveBeenLastCalledWith('company-1', 12, 'xlsx');
        expect(mockedDownloadFromUrl).toHaveBeenLastCalledWith(
            'http://localhost/api/v1/exports/exp-2/download?signature=def',
            '104-1793212211001-2026-09-v1.xlsx',
        );
    });

    it('oculta los botones de exportación para los roles sin permiso', async () => {
        flags.hasCompany = true;
        flags.activeCompany = { id: 'company-1', legal_name: 'ACME C.A.' };
        useAuthStore().user = {
            id: 2,
            name: 'Usuario de consulta',
            email: 'consulta@autotributo.test',
            memberships: [{ tenant_id: 1, role: 'viewer' }],
        };

        const store = useForm104Store();
        const saved = savedDeclaration();
        store.declaration = saved;
        vi.spyOn(store, 'fetchDeclarationById').mockResolvedValue(saved);

        const router = buildRouter();
        await router.push('/declarations/104/declaracion/12');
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
        const saved = savedDeclaration();
        store.declaration = saved;
        store.exportError = 'La exportación expiró. Solicita una nueva descarga.';
        vi.spyOn(store, 'fetchDeclarationById').mockResolvedValue(saved);

        const router = buildRouter();
        await router.push('/declarations/104/declaracion/12');
        await router.isReady();

        const wrapper = mountPage(router, pinia);
        await flushPromises();

        expect(wrapper.text()).toContain('No se pudo exportar la declaración');

        await buttonWithText(wrapper, 'Cerrar').trigger('click');
        await flushPromises();

        expect(store.exportError).toBeNull();
    });
});