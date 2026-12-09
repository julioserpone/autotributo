import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { createMemoryHistory, createRouter } from 'vue-router';

import Form104SectionTable from '@/components/form104/Form104SectionTable.vue';
import type { Form104Line } from '@/stores/form104';

function line(overrides: Partial<Form104Line> = {}): Form104Line {
    return {
        field: '401',
        line_code: '401',
        section: 'ventas',
        label: 'Ventas locales gravadas',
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
        ...overrides,
    };
}

function buildRouter() {
    return createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', name: 'form-104', component: { template: '<div />' } },
            { path: '/fiscal-documents', name: 'fiscal_documents', component: { template: '<div />' } },
        ],
    });
}

async function mountTable(editable: boolean, target: Form104Line) {
    const router = buildRouter();
    await router.push('/');
    await router.isReady();

    return mount(Form104SectionTable, {
        props: {
            section: {
                key: 'ventas',
                title: 'Resumen de ventas',
                lines: [target],
                computed: 1,
                pending: 0,
            },
            editable,
        },
        global: { plugins: [router] },
    });
}

describe('Form104SectionTable', () => {
    it('no ofrece confirmar casilleros cuando el período no es editable', async () => {
        const wrapper = await mountTable(false, line());

        expect(wrapper.find('button[aria-label*="Confirmar el casillero"]').exists()).toBe(false);
    });

    it('emite el casillero a confirmar cuando el período está abierto', async () => {
        const target = line();
        const wrapper = await mountTable(true, target);

        const button = wrapper.find('button[aria-label*="Confirmar el casillero 401"]');
        expect(button.exists()).toBe(true);

        await button.trigger('click');

        expect(wrapper.emitted('override')?.[0]).toEqual([target]);
    });

    it('ofrece retirar la confirmación de un casillero ya confirmado', async () => {
        const target = line({ overridden: true, override_reason: 'Arrastre confirmado.' });
        const wrapper = await mountTable(true, target);

        const button = wrapper.find('button[aria-label*="Retirar la confirmación"]');
        expect(button.exists()).toBe(true);
        expect(wrapper.text()).toContain('Confirmado');

        await button.trigger('click');

        expect(wrapper.emitted('clear-override')?.[0]).toEqual([target]);
    });
});
