import { mount, flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

import FiscalDocumentRetentions from '@/components/fiscal-documents/FiscalDocumentRetentions.vue';
import type { FiscalDocumentRetentionApi } from '@/stores/fiscalDocuments';
import type { RetentionRateRow, RetentionTable } from '@/stores/percentageTables';

function retentionRate(overrides: Partial<RetentionRateRow> = {}): RetentionRateRow {
    return {
        id: 1,
        code: '303',
        form_103_field: null,
        rate: '2',
        rate_kind: 'fixed',
        rate_kind_label: 'Fija',
        rate_expression: null,
        changed_in_publication: false,
        label: 'Servicios profesionales',
        legal_basis: null,
        valid_from: '2026-01-01',
        valid_to: null,
        options: [],
        ...overrides,
    };
}

function retentionTable(overrides: Partial<RetentionTable> = {}): RetentionTable {
    return {
        id: 1,
        tax_type: 'IR',
        tax_type_label: 'Impuesto a la Renta',
        name: 'Retenciones enero 2026',
        effective_from: '2026-01-01',
        effective_to: null,
        status: 'active',
        status_label: 'Activa',
        revision: 1,
        published_at: null,
        source_file_name: null,
        source_checksum: null,
        row_count: 1,
        imported_by: null,
        imported_at: null,
        activated_by: null,
        activated_at: null,
        notes: null,
        rates: [retentionRate()],
        created_at: null,
        updated_at: null,
        ...overrides,
    };
}

function retentionLine(overrides: Partial<FiscalDocumentRetentionApi> = {}): FiscalDocumentRetentionApi {
    return {
        id: 17,
        tax_type: 'IR',
        retention_code: null,
        retention_rate: null,
        base_cents: 10_000,
        rate: '2',
        amount_cents: 200,
        support_document_type: '01',
        document_number: '001-001-000000013',
        support_document_date: '2026-09-10',
        requires_review: true,
        ...overrides,
    };
}

describe('FiscalDocumentRetentions', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('ofrece solo códigos de una tabla activa que cubre la fecha del comprobante', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({
            data: [
                retentionTable(),
                retentionTable({
                    id: 2,
                    effective_from: '2026-10-01',
                    rates: [retentionRate({
                        id: 2,
                        code: '999',
                    })],
                }),
                retentionTable({
                    id: 3,
                    status: 'superseded',
                    rates: [retentionRate({
                        id: 3,
                        code: '111',
                    })],
                }),
                retentionTable({
                    id: 4,
                    tax_type: 'IVA',
                    rates: [retentionRate({
                        id: 4,
                        code: '3440',
                    })],
                }),
            ],
        }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FiscalDocumentRetentions, {
            props: {
                documentId: '01J00000000000000000000000',
                issueDate: '2026-09-10',
                retentions: [retentionLine()],
            },
        });
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/v1/retention-tables?status=active',
            expect.objectContaining({ method: 'GET' }),
        );
        await wrapper.find('button[role="combobox"]').trigger('click');
        await flushPromises();

        expect(document.body.textContent).toContain('303 · Servicios profesionales');
        expect(document.body.textContent).not.toContain('999');
        expect(document.body.textContent).not.toContain('111');
        expect(document.body.textContent).not.toContain('3440');
    });

    it('muestra el código y los valores retenidos y abre el detalle del documento de sustento', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(JSON.stringify({
            data: {
                id: '01J00000000000000000000001',
                document_type: '01',
                number: '001-001-000000013',
                issue_date: '2026-09-10',
                status: 'authorized',
                issuer_name: 'PROVEEDOR DE PRUEBA S.A.',
                issuer_ruc: '1758871873001',
                receiver_name: 'CLIENTE DE PRUEBA CIA. LTDA.',
                receiver_ruc: '1790012345001',
                subtotal_cents: 10_000,
                tax_cents: 1_500,
                total_cents: 11_500,
                items: [
                    {
                        line_number: 1,
                        description: 'Servicio de mantenimiento',
                        subtotal_cents: 10_000,
                        total_cents: 11_500,
                        taxes: [
                            {
                                tax_code: '2',
                                sri_percentage_code: '4',
                                rate: '15',
                                amount_cents: 1_500,
                            },
                        ],
                    },
                ],
            },
        }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = mount(FiscalDocumentRetentions, {
            props: {
                documentId: '01J00000000000000000000000',
                issueDate: '2026-09-10',
                retentions: [
                    retentionLine({
                        retention_code: '303',
                        document_number: '001001000000013',
                        requires_review: false,
                    }),
                    retentionLine({
                        id: 18,
                        tax_type: 'IVA',
                        retention_code: '9',
                        base_cents: 9_000,
                        rate: '30',
                        amount_cents: 2_700,
                        document_number: '001001000000013',
                        requires_review: false,
                    }),
                ],
            },
        });
        await flushPromises();

        expect(wrapper.text()).toContain('Código 303');
        expect(wrapper.text()).toContain('Código 9');
        expect(wrapper.text()).toContain('Factura · 001-001-000000013');
        expect(wrapper.text()).toMatch(/2[,.]00\s*%/);
        expect(wrapper.text()).toMatch(/30[,.]00\s*%/);

        const supportButton = wrapper.findAll('button').find((button) => button.text().includes('Ver sustento'));
        expect(supportButton).toBeDefined();
        await supportButton?.trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/api/v1/fiscal_documents/01J00000000000000000000000/retentions/17/supporting-document',
            expect.objectContaining({ method: 'GET' }),
        );
        expect(document.body.textContent).toContain('PROVEEDOR DE PRUEBA S.A.');
        expect(document.body.textContent).toContain('Autorizado');
        expect(document.body.textContent).toContain('Servicio de mantenimiento');
        expect(document.body.textContent).toContain('Detalle de la factura');
        expect(document.body.textContent).toContain('Total factura');
        expect(document.body.textContent).toContain('001-001-000000013');
        expect(document.body.textContent).toMatch(/115[,.]00/);
        expect(document.body.textContent).not.toContain('Valores retenidos para este sustento');
    });

    it('explica cuando faltan datos para localizar el documento de sustento', async () => {
        const wrapper = mount(FiscalDocumentRetentions, {
            props: {
                documentId: '01J00000000000000000000000',
                issueDate: '2026-09-10',
                retentions: [
                    retentionLine({
                        support_document_type: null,
                        requires_review: false,
                    }),
                ],
            },
        });
        await flushPromises();

        const supportButton = wrapper.findAll('button').find((button) => button.text().includes('Ver sustento'));
        expect(supportButton).toBeDefined();
        await supportButton?.trigger('click');
        await flushPromises();

        expect(document.body.textContent).toContain('Faltan datos para localizar el comprobante de sustento.');
        expect(document.body.textContent).not.toContain('Cargando comprobante de sustento');
    });
});
