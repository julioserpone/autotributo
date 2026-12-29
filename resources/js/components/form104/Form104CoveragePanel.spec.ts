import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import Form104CoveragePanel from '@/components/form104/Form104CoveragePanel.vue';
import type { Form104Coverage } from '@/stores/form104';

function coverage(overrides: Partial<Form104Coverage> = {}): Form104Coverage {
    return {
        source: 'draft',
        company: { public_id: 'company-1' },
        period: {
            year: 2026,
            month: 9,
            period_kind: 'monthly',
            period_label: 'Septiembre 2026',
            from: '2026-09-01',
            to: '2026-09-30',
            ruleset: 'FORM_104_V2025_02_CURRENT',
            has_period: true,
            status: 'open',
            aggregation_status: 'completed',
            aggregation_error: null,
        },
        declaration: null,
        summary: {
            total_lines: 10,
            calculated: 4,
            provisional: 3,
            manual: 1,
            no_source: 2,
            not_applicable: 0,
            overridden: 1,
            coverage_percent: 50,
        },
        lines: [
            {
                field: '500',
                label: 'Base gravada con derecho a crédito',
                section: 'compras',
                group: 'compras',
                block: 'compras',
                status: 'no_source',
                status_label: 'Sin fuente',
                value_cents: null,
                requires_signoff: false,
                overridden: false,
                incomplete: false,
                missing: ['iva_nature_pending'],
                note: 'Requiere naturaleza IVA.',
            },
            {
                field: '401',
                label: 'Ventas locales gravadas',
                section: 'ventas',
                group: 'ventas',
                block: 'ventas',
                status: 'provisional',
                status_label: 'Provisional',
                value_cents: 100_000,
                requires_signoff: true,
                overridden: false,
                incomplete: false,
                missing: ['signoff_required'],
                note: 'Provisional.',
            },
        ],
        documents: {
            issued: 1,
            issued_cancelled: 0,
            received: 2,
            received_cancelled: 0,
            withholdings_received: 0,
            items_total: 3,
            items_iva_nature_confirmed: 1,
            items_iva_nature_pending: 2,
            items_classification_pending: 1,
        },
        rates: [],
        reconciliation: {
            iva_nature: { balanced: null },
            pending_base_cents: { sales: 10_000, purchases: 20_000 },
            validation_findings: [],
        },
        gaps: [
            { code: 'iva_nature_pending', label: 'Naturaleza IVA pendiente por ítem', count: 2 },
        ],
        closure: {
            ready: false,
            blockers: ['iva_nature_pending', 'classification_pending'],
        },
        comparison: null,
        ...overrides,
    };
}

describe('Form104CoveragePanel', () => {
    it('muestra el resumen, pendientes y carencias del diagnóstico', () => {
        const wrapper = mount(Form104CoveragePanel, {
            props: { coverage: coverage() },
        });

        expect(wrapper.text()).toContain('Cobertura 50%');
        expect(wrapper.text()).toContain('Sin fuente');
        expect(wrapper.text()).toContain('Hay líneas con naturaleza IVA pendiente.');
        expect(wrapper.text()).toContain('Naturaleza IVA pendiente por ítem · 2');
        expect(wrapper.text()).toContain('Casillero');
        expect(wrapper.text()).toContain('500');
        expect(wrapper.text()).toContain('Naturaleza IVA pendiente');
    });

    it('muestra la comparación con el borrador actual de una declaración guardada', () => {
        const wrapper = mount(Form104CoveragePanel, {
            props: {
                coverage: coverage({
                    source: 'declaration',
                    declaration: {
                        id: 7,
                        version: 2,
                        status: 'approved',
                        status_label: 'Aprobada',
                        checksum: 'abc',
                    },
                    comparison: {
                        has_differences: true,
                        differences: [
                            {
                                field: '500',
                                saved_value_cents: null,
                                current_value_cents: 20_000,
                                saved_status: 'no_source',
                                current_status: 'provisional',
                            },
                        ],
                    },
                }),
                title: 'Cobertura de la declaración guardada',
            },
        });

        expect(wrapper.text()).toContain('versión 2 (Aprobada)');
        expect(wrapper.text()).toContain('Casillero 500: guardado — (no_source)');
        expect(wrapper.text()).toContain('actual');
    });

    it('muestra el estado listo para cierre y emite reintento', async () => {
        const wrapper = mount(Form104CoveragePanel, {
            props: {
                coverage: coverage({ closure: { ready: true, blockers: [] } }),
            },
        });

        expect(wrapper.text()).toContain('Sin pendientes bloqueantes');

        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('Actualizar cobertura'));
        expect(button).toBeDefined();

        await button?.trigger('click');

        expect(wrapper.emitted('retry')).toHaveLength(1);
    });

    it('muestra el error de carga', () => {
        const wrapper = mount(Form104CoveragePanel, {
            props: { coverage: null, error: 'Falla de red' },
        });

        expect(wrapper.text()).toContain('No se pudo cargar la cobertura');
        expect(wrapper.text()).toContain('Falla de red');
    });
});
