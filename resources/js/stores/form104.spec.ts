import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { getJson, postJson } from '@/lib/api';
import { useForm104Store } from '@/stores/form104';

vi.mock('@/lib/api', () => ({ getJson: vi.fn(), postJson: vi.fn() }));

const mockedGetJson = vi.mocked(getJson);
const mockedPostJson = vi.mocked(postJson);

const line = (overrides: Partial<Record<string, unknown>> = {}) => ({
    field: '401',
    line_code: '401',
    section: 'ventas',
    label: 'Ventas locales gravadas tarifa diferente de cero',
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
    note: null,
    ...overrides,
});

const payload = {
    data: {
        company: { public_id: 'company-1', legal_name: 'ACME C.A.', ruc: '1790012345001' },
        period: {
            form_code: '104',
            resolution: 'NAC-DGERCGC16-00000210',
            year: 2026,
            month: 9,
            from: '2026-09-01',
            to: '2026-09-30',
            status: 'open',
            locked_at: null,
            computed_at: '2026-09-30T10:00:00Z',
            has_period: true,
            aggregation_status: 'completed',
            aggregation_error: null,
            aggregated_at: '2026-09-30T10:00:00Z',
        },
        status: {
            draft: true,
            editable: false,
            source: 'period_aggregates',
            requires_signoff: true,
            notice: 'Borrador derivado de los comprobantes importados.',
        },
        lines: [
            line(),
            line({ field: '890', line_code: '890', section: 'pago', manual: true, value_cents: null, unavailable: true }),
        ],
        proportionality: {
            sales_zero: 0,
            sales_general: 100_000,
            proportionality_factor: null,
            proportionality_complement: null,
            purchases_common_tax_to_credit: null,
        },
        previous_periods: [],
        findings: [
            { code: 'TOTALS_MISMATCH', label: 'TOTALS_MISMATCH', severity: 'critical', total: 2 },
        ],
        official_form: {
            form_code: '104',
            resolution: 'NAC-DGERCGC16-00000210',
            sections: [
                { key: 'ventas', title: 'Resumen de ventas y otras operaciones del período' },
                { key: 'pago', title: 'Total consolidado y pago' },
            ],
        },
    },
};

describe('useForm104Store', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        mockedGetJson.mockReset();
        mockedPostJson.mockReset();
    });

    it('carga el borrador del período activo con sus secciones y campos', async () => {
        mockedGetJson.mockResolvedValueOnce(payload);

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await store.fetchDraft('company-1');

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104?year=2026&month=9',
        );
        expect(store.loading).toBe(false);
        expect(store.error).toBeNull();
        expect(store.draft?.period.resolution).toBe('NAC-DGERCGC16-00000210');
        expect(store.sections).toHaveLength(2);
        expect(store.lines).toHaveLength(2);
        expect(store.computedFields).toBe(1);
        expect(store.pendingFields).toBe(1);
        expect(store.blockingFindings).toBe(2);
        expect(store.hasPeriod).toBe(true);
    });

    it('expone el error y vacía el borrador cuando la petición falla', async () => {
        mockedGetJson.mockRejectedValueOnce(new Error('Servicio no disponible'));

        const store = useForm104Store();

        await store.fetchDraft('company-1');

        expect(store.error).toBe('Servicio no disponible');
        expect(store.draft).toBeNull();
        expect(store.lines).toEqual([]);
        expect(store.blockingFindings).toBe(0);
    });

    it('reset limpia el estado', async () => {
        mockedGetJson.mockResolvedValueOnce(payload);

        const store = useForm104Store();
        await store.fetchDraft('company-1');

        store.reset();

        expect(store.draft).toBeNull();
        expect(store.error).toBeNull();
        expect(store.loading).toBe(false);
        expect(store.recomputing).toBe(false);
    });

    it('recalcula los agregados del período activo (F5-07d)', async () => {
        mockedPostJson.mockResolvedValueOnce({ data: [] });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await expect(store.recompute('company-1')).resolves.toBe(true);

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/period-aggregates/recompute',
            { year: 2026, month: 9 },
        );
        expect(store.recomputing).toBe(false);
        expect(store.error).toBeNull();
    });

    it('expone el error cuando el recálculo falla', async () => {
        mockedPostJson.mockRejectedValueOnce(new Error('La agregación falló'));

        const store = useForm104Store();

        await expect(store.recompute('company-1')).resolves.toBe(false);

        expect(store.error).toBe('La agregación falló');
        expect(store.recomputing).toBe(false);
    });

    it('guarda el borrador como declaración versionada (F5-02)', async () => {
        mockedPostJson.mockResolvedValueOnce({
            data: {
                id: 10,
                form_code: '104',
                year: 2026,
                month: 9,
                version: 1,
                status: 'draft',
                status_label: 'Borrador',
                checksum: 'a'.repeat(64),
                supersedes_id: null,
                approved_at: null,
                filed_at: null,
                filed_reference: null,
                locked_at: null,
                created_at: '2026-11-30T10:00:00Z',
                updated_at: '2026-11-30T10:00:00Z',
                history: [],
                payload: payload.data,
            },
        });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await expect(store.saveDraft('company-1')).resolves.toBe(true);

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104',
            { year: 2026, month: 9 },
        );
        expect(store.declaration?.version).toBe(1);
        expect(store.saving).toBe(false);
        expect(store.saveError).toBeNull();
    });

    it('envía el motivo al generar una versión nueva (F5-05)', async () => {
        mockedPostJson.mockResolvedValueOnce({ data: { id: 11 } });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await store.saveDraft('company-1', '  Se corrigió una retención.  ');

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104',
            { year: 2026, month: 9, reason: '  Se corrigió una retención.  ' },
        );
    });

    it('expone el error cuando el período no está listo para guardar', async () => {
        mockedPostJson.mockRejectedValueOnce(new Error('La agregación del período no está completa.'));

        const store = useForm104Store();

        await expect(store.saveDraft('company-1')).resolves.toBe(false);

        expect(store.saveError).toBe('La agregación del período no está completa.');
        expect(store.saving).toBe(false);
    });

    it('lee la última declaración guardada del período (F5-02)', async () => {
        mockedGetJson.mockResolvedValueOnce({ data: null });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await store.fetchDeclaration('company-1');

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/declaration?year=2026&month=9',
        );
        expect(store.declaration).toBeNull();
    });

    it('mueve la declaración por su ciclo de vida (F5-05)', async () => {
        mockedPostJson.mockResolvedValueOnce({
            data: { id: 10, status: 'approved', status_label: 'Aprobada', history: [] },
        });

        const store = useForm104Store();

        await expect(store.transitionDeclaration('company-1', 10, 'approve')).resolves.toBe(true);

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/10/approve',
            {},
        );
        expect(store.declaration?.status).toBe('approved');
        expect(store.transitioning).toBe(false);
        expect(store.transitioningAction).toBeNull();
        expect(store.lifecycleError).toBeNull();
    });

    it('expone la acción en curso para que solo su botón muestre el spinner (F5-05)', async () => {
        let resolveRequest: (value: { data: { id: number; status: string } }) => void = () => {};

        mockedPostJson.mockReturnValueOnce(
            new Promise((resolve) => {
                resolveRequest = resolve;
            }),
        );

        const store = useForm104Store();
        const pending = store.transitionDeclaration('company-1', 10, 'request-changes', {
            reason: 'Falta una retención.',
        });

        expect(store.transitioningAction).toBe('request-changes');
        expect(store.transitioning).toBe(true);

        resolveRequest({ data: { id: 10, status: 'draft' } });
        await expect(pending).resolves.toBe(true);

        expect(store.transitioningAction).toBeNull();
        expect(store.transitioning).toBe(false);
    });

    it('envía la referencia al registrar la presentación (F5-05)', async () => {
        mockedPostJson.mockResolvedValueOnce({ data: { id: 10, status: 'filed' } });

        const store = useForm104Store();

        await store.transitionDeclaration('company-1', 10, 'file', {
            filed_reference: '104-2026-09-000123',
        });

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/10/file',
            { filed_reference: '104-2026-09-000123' },
        );
    });

    it('expone el error de una transición no permitida (F5-05)', async () => {
        mockedPostJson.mockRejectedValueOnce(new Error('No se puede pasar de «Borrador» a «Aprobada».'));

        const store = useForm104Store();

        await expect(store.transitionDeclaration('company-1', 10, 'approve')).resolves.toBe(false);

        expect(store.lifecycleError).toBe('No se puede pasar de «Borrador» a «Aprobada».');
        expect(store.transitioning).toBe(false);
    });
});
