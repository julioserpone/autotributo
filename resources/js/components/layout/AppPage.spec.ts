import { mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import AppPage from '@/components/layout/AppPage.vue';

vi.mock('@/stores/health', () => ({
    useHealthStore: () => ({ status: 'ok', check: vi.fn() }),
}));

describe('AppPage', () => {
    let pinia: ReturnType<typeof createPinia>;

    beforeEach(() => {
        pinia = createPinia();
        setActivePinia(pinia);
    });

    it('renderiza el título, la descripción, las acciones y el contenido', async () => {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/', name: 'dashboard', component: { template: '<div />' } }],
        });
        await router.push('/');

        const wrapper = mount(AppPage, {
            props: { title: 'Panel Tributario', description: 'Resumen del período.' },
            slots: {
                default: '<p>Contenido</p>',
                actions: '<button type="button">Acción</button>',
            },
            global: {
                plugins: [pinia, router],
            },
        });

        expect(wrapper.get('h1').text()).toBe('Panel Tributario');
        expect(wrapper.text()).toContain('Resumen del período.');
        expect(wrapper.text()).toContain('Contenido');
        expect(wrapper.text()).toContain('Acción');
        expect(wrapper.get('main').attributes('id')).toBe('contenido');
    });

    it('renderiza la barra de acciones bajo la cabecera', async () => {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/', name: 'dashboard', component: { template: '<div />' } }],
        });
        await router.push('/');

        const wrapper = mount(AppPage, {
            props: { title: 'Formulario 104' },
            slots: {
                default: '<p>Contenido</p>',
                toolbar: '<button type="button">Declaraciones</button>',
            },
            global: {
                plugins: [pinia, router],
            },
        });

        const toolbar = wrapper.findAll('[data-slot="left"]').at(-1);
        expect(toolbar?.text()).toContain('Declaraciones');
        expect(wrapper.get('h1').text()).toBe('Formulario 104');
    });

    it('no estira el slot derecho vacío en móvil', async () => {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/', name: 'dashboard', component: { template: '<div />' } }],
        });
        await router.push('/');

        const wrapper = mount(AppPage, {
            props: { title: 'Formulario 104' },
            slots: {
                default: '<p>Contenido</p>',
                toolbar: '<button type="button">Declaraciones</button>',
            },
            global: {
                plugins: [pinia, router],
            },
        });

        const toolbar = wrapper.findAll('[data-slot="root"]').at(-1);
        const right = toolbar?.find('[data-slot="right"]');

        // El contenedor derecho siempre existe, pero sin contenido no debe
        // ocupar el ancho completo: empujaba los botones fuera de su caja.
        expect(right?.exists()).toBe(true);
        expect(right?.text()).toBe('');
        expect(right?.classes()).not.toContain('max-sm:w-full');
    });

    it('estira ambos slots cuando la barra tiene acciones a la derecha', async () => {
        const router = createRouter({
            history: createMemoryHistory(),
            routes: [{ path: '/', name: 'dashboard', component: { template: '<div />' } }],
        });
        await router.push('/');

        const wrapper = mount(AppPage, {
            props: { title: 'Formulario 104' },
            slots: {
                default: '<p>Contenido</p>',
                toolbar: '<button type="button">Declaraciones</button>',
                'toolbar-right': '<button type="button">Guardar</button>',
            },
            global: {
                plugins: [pinia, router],
            },
        });

        const toolbar = wrapper.findAll('[data-slot="root"]').at(-1);
        const right = toolbar?.find('[data-slot="right"]');

        expect(right?.text()).toContain('Guardar');
        expect(right?.classes()).toContain('max-sm:w-full');
    });
});
