import { flushPromises, mount } from '@vue/test-utils';
import { createMemoryHistory, createRouter } from 'vue-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

import FiscalDocumentItemsClassification from '@/components/fiscal-documents/FiscalDocumentItemsClassification.vue';
import type { FiscalDocumentItemApi } from '@/stores/fiscalDocuments';

function item(overrides: Partial<FiscalDocumentItemApi> = {}): FiscalDocumentItemApi {
    return {
        id: 1,
        line_number: 1,
        description: 'Servicios de consultoría contable',
        main_code: 'SRV-001',
        auxiliary_code: null,
        quantity: '1.000000',
        unit_price: '100.00',
        discount: '0.00',
        subtotal_cents: 10_000,
        total_cents: 11_500,
        taxes: [],
        iva_nature: {
            value: null,
            status: 'pending',
            source: null,
            note: null,
            rule: null,
            reviewed_by: null,
            reviewed_at: null,
        },
        classification: {
            status: 'auto',
            expense_category_id: 3,
            expense_category: { id: 3, code: 'servicios', name: 'Servicios profesionales' },
            method: 'rule',
            confidence: 1,
            prompt_version: null,
        },
        ...overrides,
    };
}

async function mountComponent(
    items: FiscalDocumentItemApi[],
    loading = false,
    props: Record<string, unknown> = {},
) {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { path: '/', name: 'dashboard', component: { template: '<div />' } },
            { path: '/classifications', name: 'classifications', component: { template: '<div />' } },
        ],
    });
    await router.push('/');
    await router.isReady();

    return mount(FiscalDocumentItemsClassification, {
        props: { items, loading, ...props },
        global: { plugins: [router] },
    });
}

describe('FiscalDocumentItemsClassification', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('muestra la categoría y el estado de una línea clasificada por regla', async () => {
        const wrapper = await mountComponent([item()]);

        expect(wrapper.text()).toContain('Servicios de consultoría contable');
        expect(wrapper.text()).toContain('Automática');
        expect(wrapper.text()).toContain('Servicios profesionales');
        expect(wrapper.text()).toContain('Regla');
        expect(wrapper.text()).toContain('100 %');
        expect(wrapper.text()).toContain('$115.00');
    });

    it('muestra el desglose de impuestos recibido por línea', async () => {
        const wrapper = await mountComponent([
            item({
                taxes: [{
                    tax_code: '2',
                    sri_percentage_code: '4',
                    rate: '15.000000',
                    base_cents: 10_000,
                    amount_cents: 1_500,
                }],
            }),
        ]);

        expect(wrapper.text()).toContain('Impuesto 2/4 (15.000000 %)');
        expect(wrapper.text()).toContain('base $100.00, valor $15.00');
    });

    it('marca como en revisión una sugerencia de IA con confianza baja y enlaza a la cola', async () => {
        const wrapper = await mountComponent([
            item({
                classification: {
                    status: 'review',
                    expense_category_id: 7,
                    expense_category: { id: 7, code: 'combustible', name: 'Combustible' },
                    method: 'llm',
                    confidence: 0.62,
                    prompt_version: 'v1',
                },
            }),
        ]);

        expect(wrapper.text()).toContain('En revisión');
        expect(wrapper.text()).toContain('IA');
        expect(wrapper.text()).toContain('62 %');
        expect(wrapper.text()).toContain('Revisar');
    });

    it('muestra las líneas sin clasificar sin categoría ni confianza', async () => {
        const wrapper = await mountComponent([
            item({
                classification: {
                    status: 'pending',
                    expense_category_id: null,
                    expense_category: null,
                    method: null,
                    confidence: null,
                    prompt_version: null,
                },
            }),
        ]);

        expect(wrapper.text()).toContain('Sin clasificar');
        expect(wrapper.text()).not.toContain('Regla');
        expect(wrapper.text()).not.toContain('%');
    });

    it('resume los estados de todas las líneas', async () => {
        const wrapper = await mountComponent([
            item(),
            item({ line_number: 2, classification: { ...item().classification, status: 'review' } }),
            item({ line_number: 3, classification: { ...item().classification, status: 'pending', expense_category: null, method: null, confidence: null } }),
        ]);

        expect(wrapper.text()).toContain('Automática: 1');
        expect(wrapper.text()).toContain('En revisión: 1');
        expect(wrapper.text()).toContain('Sin clasificar: 1');
    });

    it('avisa cuando el comprobante no trae líneas', async () => {
        const wrapper = await mountComponent([]);

        expect(wrapper.text()).toContain('no trae líneas de detalle');
    });

    it('muestra esqueletos mientras carga', async () => {
        const wrapper = await mountComponent([], true);

        expect(wrapper.findAll('.animate-pulse').length).toBeGreaterThan(0);
        expect(wrapper.text()).not.toContain('no trae líneas de detalle');
    });

    it('muestra la naturaleza IVA confirmada con su etiqueta y revisor', async () => {
        const wrapper = await mountComponent(
            [
                item({
                    iva_nature: {
                        value: 'general_with_credit',
                        status: 'confirmed',
                        source: 'manual',
                        note: 'Factura con sustento revisado.',
                        rule: null,
                        reviewed_by: { id: 4, name: 'Contadora General' },
                        reviewed_at: '2026-09-11T10:00:00-05:00',
                    },
                }),
            ],
            false,
            { documentId: 'doc-1', direction: 'purchases' },
        );

        expect(wrapper.text()).toContain('Naturaleza IVA confirmada');
        expect(wrapper.text()).toContain('Gravado general con derecho a crédito');
        expect(wrapper.text()).toContain('Revisado por Contadora General');
        expect(wrapper.text()).toContain('Factura con sustento revisado.');
        expect(wrapper.text()).not.toContain('Naturaleza IVA pendiente');
    });

    it('muestra la procedencia de una naturaleza IVA aplicada por una regla', async () => {
        const wrapper = await mountComponent(
            [
                item({
                    iva_nature: {
                        value: 'general_with_credit',
                        status: 'confirmed',
                        source: 'rule',
                        note: null,
                        rule: { id: 7, match_type: 'main_code', pattern: 'SRV-001' },
                        reviewed_by: { id: 2, name: 'Contadora' },
                        reviewed_at: '2026-09-11T10:00:00-05:00',
                    },
                }),
            ],
            false,
            { documentId: 'doc-1', direction: 'purchases', canReview: false },
        );

        expect(wrapper.text()).toContain('Aplicada por regla');
        expect(wrapper.text()).toContain('Regla #7');
        expect(wrapper.text()).toContain('código: SRV-001');
        expect(wrapper.text()).not.toContain('Captura manual');
    });

    it('permite crear una regla explícita al confirmar una línea', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({
            data: {},
            meta: {
                rule_created: true,
                rule_applied: 3,
                iva_nature_rule: { match_type: 'main_code', pattern: 'SRV-001' },
            },
        }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = await mountComponent([item()], false, {
            documentId: 'doc-1',
            direction: 'sales',
            canManageRules: true,
        });

        await wrapper.find('button[role="combobox"]').trigger('click');
        await flushPromises();

        const option = Array.from(document.body.querySelectorAll('[role="option"]'))
            .find((element) => element.textContent?.includes('Gravado general') && !element.textContent?.includes('Activo'));
        expect(option).toBeDefined();
        (option as HTMLElement).dispatchEvent(new PointerEvent('pointermove', { bubbles: true }));
        (option as HTMLElement).dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
        await flushPromises();

        const createRuleCheckbox = wrapper.findAll('[role="checkbox"]')
            .find((element) => element.element.closest('[data-slot="root"]')?.textContent?.includes('Crear regla') === true);
        expect(createRuleCheckbox).toBeDefined();
        await createRuleCheckbox?.trigger('click');
        await flushPromises();

        const confirmButton = wrapper.findAll('button').find((button) => button.text().includes('Confirmar'));
        expect(confirmButton).toBeDefined();
        await confirmButton?.trigger('click');
        await flushPromises();

        const body = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body)) as Record<string, unknown>;
        expect(body.create_rule).toBe(true);
        expect(wrapper.text()).toContain('Regla creada');
        expect(wrapper.text()).toContain('3 líneas pendientes actualizadas');
        expect(wrapper.emitted('updated')).toHaveLength(1);
    });

    it('oculta la opción de crear regla sin permiso de administración', async () => {
        const wrapper = await mountComponent([item()], false, {
            documentId: 'doc-1',
            direction: 'sales',
            canManageRules: false,
        });

        expect(wrapper.text()).not.toContain('Crear regla');
    });

    it('revierte una naturaleza IVA confirmada a pendiente', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: {} }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = await mountComponent(
            [
                item({
                    iva_nature: {
                        value: 'general',
                        status: 'confirmed',
                        source: 'manual',
                        note: null,
                        rule: null,
                        reviewed_by: { id: 1, name: 'Contadora' },
                        reviewed_at: '2026-09-11T10:00:00-05:00',
                    },
                }),
            ],
            false,
            { documentId: 'doc-1', direction: 'sales' },
        );

        const revertButton = wrapper.findAll('button').find((button) => button.text().includes('Revertir a pendiente'));
        expect(revertButton).toBeDefined();
        await revertButton?.trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/v1/fiscal_documents/doc-1/items/1/iva-nature',
            expect.objectContaining({ method: 'DELETE' }),
        );
        expect(wrapper.text()).toContain('revertida a pendiente');
        expect(wrapper.emitted('updated')).toHaveLength(1);
    });

    it('oculta los controles de captura sin permiso de revisión', async () => {
        const wrapper = await mountComponent([item()], false, {
            documentId: 'doc-1',
            direction: 'sales',
            canReview: false,
        });

        expect(wrapper.text()).toContain('Naturaleza IVA pendiente');
        expect(wrapper.text()).not.toContain('Confirmar');
        expect(wrapper.find('button[role="combobox"]').exists()).toBe(false);
    });

    it('monta las opciones en una capa superior al drawer del detalle', async () => {
        const wrapper = await mountComponent([item()], false, {
            documentId: '01J00000000000000000000000',
            direction: 'sales',
        });

        await wrapper.find('button[role="combobox"]').trigger('click');
        await flushPromises();

        const option = Array.from(document.body.querySelectorAll('[role="option"]'))
            .find((element) => element.textContent?.includes('Gravado general') && !element.textContent?.includes('Activo'));

        expect(option).toBeDefined();
        // El `USlideover` del detalle usa `z-30`; el popover de `USelect` se
        // teleporta a `body` y debe quedar por encima para que se pueda elegir.
        expect(option?.closest('.z-50')).not.toBeNull();
    });

    it('confirma la naturaleza IVA de una línea y emite updated', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({ data: {} }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = await mountComponent([item()], false, {
            documentId: '01J00000000000000000000000',
            direction: 'sales',
        });

        await wrapper.find('button[role="combobox"]').trigger('click');
        await flushPromises();

        const option = Array.from(document.body.querySelectorAll('[role="option"]'))
            .find((element) => element.textContent?.includes('Gravado general') && !element.textContent?.includes('Activo'));
        expect(option).toBeDefined();
        (option as HTMLElement).dispatchEvent(new PointerEvent('pointermove', { bubbles: true }));
        (option as HTMLElement).dispatchEvent(new PointerEvent('pointerup', { bubbles: true }));
        await flushPromises();

        const confirmButton = wrapper.findAll('button').find((button) => button.text().includes('Confirmar'));
        expect(confirmButton).toBeDefined();
        await confirmButton?.trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/v1/fiscal_documents/01J00000000000000000000000/items/1/iva-nature',
            expect.objectContaining({ method: 'PATCH' }),
        );

        const body = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body)) as Record<string, unknown>;
        expect(body.iva_nature).toBe('general');
        expect(wrapper.emitted('updated')).toHaveLength(1);
    });
});
