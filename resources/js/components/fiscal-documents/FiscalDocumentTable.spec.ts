import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import FiscalDocumentTable, { type FiscalDocumentRow } from '@/components/fiscal-documents/FiscalDocumentTable.vue';

function row(overrides: Partial<FiscalDocumentRow> = {}): FiscalDocumentRow {
    return {
        id: 'doc-1',
        number: '001-001-000000001',
        documentType: 'Factura',
        issuerName: 'PROVEEDOR S.A.',
        issuerRuc: '1790016919001',
        issueDate: '10 sep 2026',
        subtotalCents: 10_000,
        taxCents: 1_500,
        totalCents: 11_500,
        status: 'authorized',
        direction: 'received',
        rideUrl: null,
        ...overrides,
    };
}

describe('FiscalDocumentTable', () => {
    it('señala en la bandeja los comprobantes con naturaleza IVA pendiente o parcial', () => {
        const wrapper = mount(FiscalDocumentTable, {
            props: {
                fiscalDocuments: [
                    row({ id: 'pending', ivaNatureStatus: 'pending', ivaNaturePending: 2, ivaNatureConfirmed: 0, ivaNatureTotal: 2 }),
                    row({ id: 'partial', ivaNatureStatus: 'partial', ivaNaturePending: 1, ivaNatureConfirmed: 1, ivaNatureTotal: 2 }),
                    row({ id: 'complete', ivaNatureStatus: 'complete', ivaNaturePending: 0, ivaNatureConfirmed: 2, ivaNatureTotal: 2 }),
                    row({ id: 'empty', ivaNatureStatus: 'not_applicable', ivaNaturePending: 0, ivaNatureConfirmed: 0, ivaNatureTotal: 0 }),
                ],
            },
        });

        expect(wrapper.text()).toContain('2 por clasificar IVA');
        expect(wrapper.text()).toContain('Pendiente 2/2');
        expect(wrapper.text()).toContain('Parcial 1/2');
        expect(wrapper.text()).toContain('Completa');
        expect(wrapper.text()).toContain('Sin líneas');
    });

    it('no muestra el aviso cuando ningún comprobante tiene naturaleza pendiente', () => {
        const wrapper = mount(FiscalDocumentTable, {
            props: {
                fiscalDocuments: [
                    row({ id: 'complete', ivaNatureStatus: 'complete', ivaNaturePending: 0, ivaNatureConfirmed: 1, ivaNatureTotal: 1 }),
                ],
            },
        });

        expect(wrapper.text()).not.toContain('por clasificar IVA');
        expect(wrapper.text()).toContain('Completa');
    });
});
