import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import IvaNatureRulesPage from '@/pages/IvaNatureRulesPage.vue';
import { useAuthStore } from '@/stores/auth';

const rule = {
    id: 12,
    direction: 'purchases',
    match_type: 'main_code',
    match_type_label: 'Código principal del ítem',
    pattern: 'COAD_001',
    iva_nature: 'general_with_credit',
    iva_nature_label: 'Gravado general con derecho a crédito',
    is_active: true,
    created_by: { id: 3, name: 'Contadora General' },
    created_at: '2026-09-10T10:00:00-05:00',
    updated_at: '2026-09-10T10:00:00-05:00',
};

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), { status });
}

function buildRouter() {
    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/iva-nature-rules', name: 'iva-nature-rules', component: IvaNatureRulesPage },
            { path: '/fiscal_documents', name: 'fiscal_documents', component: { template: '<div />' } },
        ],
    });
}

async function mountPage(role: 'owner' | 'accountant' | 'viewer' = 'accountant') {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuthStore();
    auth.user = {
        id: 3,
        name: 'Contadora General',
        email: 'contadora@autotributo.test',
        memberships: [{ tenant_id: 1, role }],
    };

    const router = buildRouter();
    await router.push('/iva-nature-rules');
    await router.isReady();

    const wrapper = mount(IvaNatureRulesPage, {
        global: {
            plugins: [pinia, router],
            stubs: {
                AppShell: { template: '<div><slot /></div>' },
                AppPage: {
                    props: ['title', 'description'],
                    template: '<main><h1>{{ title }}</h1><p>{{ description }}</p><slot /></main>',
                },
            },
        },
    });
    await flushPromises();

    return wrapper;
}

describe('IvaNatureRulesPage', () => {
    beforeEach(() => {
        vi.stubGlobal('fetch', vi.fn(async (input: string, init?: RequestInit) => {
            const method = init?.method ?? 'GET';

            if (input.startsWith('/api/v1/iva-nature-rules') && method === 'GET') {
                return jsonResponse({ data: [rule] });
            }

            if (input === '/api/v1/iva-nature-rules' && method === 'POST') {
                const body = JSON.parse(String(init?.body)) as Record<string, unknown>;

                return jsonResponse({
                    data: {
                        ...rule,
                        pattern: String(body.pattern).toUpperCase(),
                    },
                    meta: { created: true, applied: 2, skipped_locked: 1 },
                }, 201);
            }

            if (input === '/api/v1/iva-nature-rules/12/apply' && method === 'POST') {
                return jsonResponse({ data: { applied: 4, documents: 2, skipped_locked: 0 } });
            }

            if (input === '/api/v1/iva-nature-rules/12' && method === 'DELETE') {
                return new Response(null, { status: 204 });
            }

            return jsonResponse({ message: 'not found' }, 404);
        }));
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('lista las reglas del estudio y permite crear una con naturaleza explícita', async () => {
        const wrapper = await mountPage();

        expect(wrapper.text()).toContain('Reglas de naturaleza IVA');
        expect(wrapper.text()).toContain('COAD_001');
        expect(wrapper.text()).toContain('Gravado general con derecho a crédito');
        expect(wrapper.text()).toContain('Contadora General');

        await wrapper.find('input[placeholder="Ej. COAD_001"]').setValue('coad_002');

        const natureCombobox = wrapper.findAll('button[role="combobox"]')
            .find((button) => button.text().includes('Seleccionar'));
        expect(natureCombobox).toBeDefined();
        await natureCombobox?.trigger('click');
        await flushPromises();

        const option = Array.from(document.body.querySelectorAll('[role="option"]'))
            .find((element) => element.textContent?.includes('Gravado general con derecho a crédito'));
        expect(option).toBeDefined();
        (option as HTMLElement).dispatchEvent(new PointerEvent('pointermove', { bubbles: true }));
        (option as HTMLElement).dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
        await flushPromises();

        const saveButton = wrapper.findAll('button').find((button) => button.text().includes('Guardar regla'));
        expect(saveButton).toBeDefined();
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        const fetchMock = vi.mocked(fetch);
        const createCall = fetchMock.mock.calls.find(([url, init]) => String(url) === '/api/v1/iva-nature-rules' && init?.method === 'POST');
        expect(createCall).toBeDefined();

        const body = JSON.parse(String(createCall?.[1]?.body)) as Record<string, unknown>;
        expect(body).toMatchObject({
            direction: 'purchases',
            match_type: 'main_code',
            pattern: 'coad_002',
            iva_nature: 'general_with_credit',
            apply_pending: true,
        });
        expect(wrapper.text()).toContain('Regla creada');
        expect(wrapper.text()).toContain('2 líneas pendientes actualizadas');
        expect(wrapper.text()).toContain('1 omitidas en períodos cerrados');
    });

    it('abre la ayuda del patrón con ejemplos y reglas de precedencia', async () => {
        const wrapper = await mountPage();
        const helpButton = wrapper.find('button[aria-label="Cómo usar el patrón"]');
        expect(helpButton.exists()).toBe(true);

        await helpButton.trigger('click');
        await flushPromises();

        const modalText = document.body.textContent ?? '';
        expect(modalText).toContain('Cómo usar el patrón');
        expect(modalText).toContain('No es una expresión regular');
        expect(modalText).toContain('COAD_001');
        expect(modalText).toContain('SERVICIO DE INTERNET');
        expect(modalText).toContain('gana la de');
        expect(modalText).toContain('código principal');
    });

    it('aplica y elimina una regla existente', async () => {
        const wrapper = await mountPage();

        const applyButton = wrapper.findAll('button').find((button) => button.text().includes('Aplicar a pendientes'));
        expect(applyButton).toBeDefined();
        await applyButton?.trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('aplicada a 4 líneas pendientes en 2 comprobantes');

        const deleteButton = wrapper.findAll('button').find((button) => button.text().includes('Eliminar'));
        expect(deleteButton).toBeDefined();
        await deleteButton?.trigger('click');
        await flushPromises();

        const fetchMock = vi.mocked(fetch);
        expect(fetchMock).toHaveBeenCalledWith(
            '/api/v1/iva-nature-rules/12',
            expect.objectContaining({ method: 'DELETE' }),
        );
        expect(wrapper.text()).toContain('Regla sobre COAD_001 eliminada');
    });

    it('muestra solo lectura para un rol sin administración de reglas', async () => {
        const wrapper = await mountPage('viewer');

        expect(wrapper.text()).toContain('Solo lectura');
        expect(wrapper.text()).not.toContain('Guardar regla');
        expect(wrapper.text()).not.toContain('Aplicar a pendientes');
    });
});
