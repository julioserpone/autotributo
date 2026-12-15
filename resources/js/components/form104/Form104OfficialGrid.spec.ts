import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import Form104OfficialGrid from '@/components/form104/Form104OfficialGrid.vue';
import type {
    Form104LayoutGroup,
    Form104LayoutRow,
    Form104Line,
} from '@/stores/form104';

function line(field: string, overrides: Partial<Form104Line> = {}): Form104Line {
    return {
        field,
        line_code: field,
        section: 'ventas',
        label: `Casillero ${field}`,
        data_type: 'amount',
        is_required: true,
        value_cents: 0,
        amount_cents: 0,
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

function row(overrides: Partial<Form104LayoutRow> = {}): Form104LayoutRow {
    return {
        key: 'row',
        label: 'Fila',
        cells: [null, null, null],
        style: 'normal',
        hint: null,
        bold: false,
        suggested: false,
        indent: false,
        muted: false,
        hidden_unless_visible: false,
        ...overrides,
    };
}

function layout(overrides: Partial<Form104LayoutGroup>[] = []): Form104LayoutGroup[] {
    return [
        {
            key: 'ventas',
            title: 'VENTAS',
            note: null,
            visibility: null,
            blocks: [
                {
                    key: 'resumen',
                    title: 'RESUMEN DE VENTAS Y OTRAS OPERACIONES',
                    kind: 'table',
                    columns: [
                        { key: 'bruto', label: 'VALOR BRUTO', subtitle: null },
                        { key: 'neto', label: 'VALOR NETO', subtitle: '(VALOR BRUTO - N/C)' },
                        { key: 'impuesto', label: 'IMPUESTO GENERADO', subtitle: null },
                    ],
                    rows: [
                        row({
                            key: 'ventas_locales',
                            label: 'Ventas locales gravadas',
                            cells: ['401', null, null],
                        }),
                        row({
                            key: 'ventas_activos',
                            label: 'Ventas de activos fijos gravadas',
                            cells: ['402', null, null],
                            muted: true,
                        }),
                        row({
                            key: 'pago_previo',
                            label: 'Pago previo',
                            cells: ['890', null, null],
                            hidden_unless_visible: true,
                        }),
                        row({
                            key: 'total_ventas',
                            label: 'TOTAL VENTAS Y OTRAS OPERACIONES',
                            cells: [null, null, '429'],
                            style: 'total',
                            hint: '(401+409)',
                            bold: true,
                        }),
                    ],
                },
                {
                    key: 'resumen_impositivo',
                    title: null,
                    kind: 'single',
                    columns: [{ key: 'value', label: '', subtitle: null }],
                    rows: [
                        row({
                            key: 'barra',
                            label: 'VALORES A PAGAR',
                            cells: [],
                            style: 'bar',
                        }),
                        row({
                            key: 'subtotal',
                            label: 'SUBTOTAL A PAGAR',
                            cells: ['620'],
                            style: 'subtotal',
                            bold: true,
                        }),
                        row({
                            key: 'credito',
                            label: 'Crédito tributario aplicable',
                            cells: ['564'],
                            suggested: true,
                        }),
                    ],
                },
            ],
            ...overrides[0],
        },
    ];
}

function mountGrid(options: {
    layout?: Form104LayoutGroup[];
    lines?: Form104Line[];
    editable?: boolean;
} = {}) {
    return mount(Form104OfficialGrid, {
        props: {
            layout: options.layout ?? layout(),
            lines: options.lines ?? [],
            editable: options.editable ?? false,
        },
    });
}

describe('Form104OfficialGrid', () => {
    it('reproduce la grilla del SRI con códigos, columnas y cifras', () => {
        const wrapper = mountGrid({
            lines: [
                line('401', { value_cents: 1_000_000 }),
                line('402', { visible: false, value_cents: 500_000 }),
                line('429', { value_cents: 1_500_000 }),
                line('620', { value_cents: 900_000 }),
                line('564', { value_cents: 50_000 }),
            ],
        });

        expect(wrapper.text()).toContain('VENTAS');
        expect(wrapper.text()).toContain('VALOR BRUTO');
        expect(wrapper.text()).toContain('VALOR NETO');
        expect(wrapper.text()).toContain('(VALOR BRUTO - N/C)');
        expect(wrapper.text()).toContain('401');
        expect(wrapper.text()).toContain('10,000.00');
        // Un casillero que no aplica al perfil se dibuja en cero, como el SRI.
        expect(wrapper.text()).toContain('0.00');
        expect(wrapper.findAll('td').map((td) => td.text())).not.toContain('5,000.00');
        expect(wrapper.text()).toContain('15,000.00');
        expect(wrapper.text()).toContain('Valor sugerido:');
        expect(wrapper.text()).toContain('500.00');
    });

    it('respeta los colores del portal: gris, naranja, subtotal y barra', () => {
        const wrapper = mountGrid({
            layout: layout(),
            lines: [line('401'), line('402'), line('429'), line('620'), line('564')],
        });

        const rows = wrapper.findAll('tr');

        expect(rows.some((tr) => tr.text().includes('Ventas de activos fijos'))).toBe(true);
        expect(
            rows.find((tr) => tr.text().includes('Ventas de activos fijos'))?.classes(),
        ).toContain('bg-[#eaeaea]');
        expect(
            rows.find((tr) => tr.text().includes('TOTAL VENTAS'))?.classes(),
        ).toContain('bg-[#f7c56f]');
        expect(
            rows.find((tr) => tr.text().includes('SUBTOTAL A PAGAR'))?.classes(),
        ).toContain('bg-[#dcdcdc]');
        expect(
            rows.find((tr) => tr.text().includes('VALORES A PAGAR'))?.classes(),
        ).toContain('bg-[#1b3a8f]');
    });

    it('oculta las filas condicionales que el perfil no habilita', () => {
        const wrapper = mountGrid({
            lines: [line('401'), line('890', { visible: false, unavailable: true })],
        });

        expect(wrapper.text()).not.toContain('Pago previo');
    });

    it('muestra un guion cuando el casillero no tiene fuente', () => {
        const wrapper = mountGrid({
            lines: [line('401', { value_cents: null, unavailable: true })],
        });

        expect(wrapper.findAll('td').some((td) => td.text() === '—')).toBe(true);
    });

    it('emite el casillero al confirmar una cifra en un período abierto', async () => {
        const wrapper = mountGrid({
            lines: [line('401', { value_cents: 1_000_000 })],
            editable: true,
        });

        const button = wrapper.get('button[aria-label="Confirmar el casillero 401"]');
        await button.trigger('click');

        const input = wrapper.get('input[aria-label="Valor numérico del casillero 401"]');
        await input.setValue('250.50');
        await wrapper.get('button[aria-label="Guardar el casillero 401"]').trigger('click');

        expect(wrapper.emitted('override')?.[0]?.[0]).toMatchObject({ field: '401', value_cents: 25_050 });
    });

    it('rechaza valores no numéricos y no emite el casillero', async () => {
        const wrapper = mountGrid({
            lines: [line('401', { value_cents: 1_000_000 })],
            editable: true,
        });

        await wrapper.get('button[aria-label="Confirmar el casillero 401"]').trigger('click');
        const input = wrapper.get('input[aria-label="Valor numérico del casillero 401"]');
        await input.setValue('abc');
        await wrapper.get('button[aria-label="Guardar el casillero 401"]').trigger('click');

        expect(wrapper.emitted('override')).toBeUndefined();
        expect(wrapper.text()).toContain('Ingresa un valor numérico');
    });

    it('edita también las filas grises y bloquea solo los totales en naranja', async () => {
        const wrapper = mountGrid({
            lines: [
                line('401'),
                line('402', { value_cents: 500_000 }),
                line('429', { value_cents: 1_500_000 }),
            ],
            editable: true,
        });

        // La fila gris (402) es editable.
        expect(wrapper.find('button[aria-label="Confirmar el casillero 402"]').exists()).toBe(true);
        // El total naranja (429) no se edita.
        expect(wrapper.find('button[aria-label="Confirmar el casillero 429"]').exists()).toBe(false);
    });

    it('no ofrece confirmar casilleros cuando el período está cerrado', () => {
        const wrapper = mountGrid({ lines: [line('401')] });

        expect(wrapper.find('button[aria-label*="Confirmar el casillero 401"]').exists()).toBe(
            false,
        );
    });

    it('no permite editar los casilleros de arrastre de la declaración anterior (F5-09f)', () => {
        const wrapper = mount(Form104OfficialGrid, {
            props: {
                layout: layout(),
                lines: [
                    line('401'),
                    line('605', { value_cents: 12_000, readonly: true }),
                ],
                editable: true,
            },
        });

        expect(wrapper.find('button[aria-label="Confirmar el casillero 401"]').exists()).toBe(true);
        expect(wrapper.find('button[aria-label="Confirmar el casillero 605"]').exists()).toBe(false);
    });
});
