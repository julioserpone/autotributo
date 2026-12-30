import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { getJson, postJson, putJson } from '@/lib/api';
import { useForm104Store } from '@/stores/form104';

vi.mock('@/lib/api', () => ({ getJson: vi.fn(), postJson: vi.fn(), putJson: vi.fn() }));

const mockedGetJson = vi.mocked(getJson);
const mockedPostJson = vi.mocked(postJson);
const mockedPutJson = vi.mocked(putJson);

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
        mockedPutJson.mockReset();
    });

    it('carga el borrador del período activo con sus secciones y campos', async () => {
        mockedGetJson.mockResolvedValueOnce(payload);

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await store.fetchDraft('company-1');

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104?year=2026&month=9&period_kind=monthly',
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
            { year: 2026, month: 9, period_kind: 'monthly' },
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
            { year: 2026, month: 9, period_kind: 'monthly' },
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
            { year: 2026, month: 9, period_kind: 'monthly', reason: '  Se corrigió una retención.  ' },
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
            '/api/v1/companies/company-1/form-104/declaration?year=2026&month=9&period_kind=monthly',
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

    it('envía la periodicidad del período al cargar y recalcular (F5-09g)', async () => {
        mockedGetJson.mockResolvedValueOnce(payload);

        const store = useForm104Store();
        store.setPeriod(2026, 7, 'semestral');

        await store.fetchDraft('company-1');

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104?year=2026&month=7&period_kind=semestral',
        );
        expect(store.periodKind).toBe('semestral');
        expect(store.periodOptions.map((option) => option.month)).toEqual([1, 7]);
    });

    it('ofrece un solo período cuando la declaración es anual', () => {
        const store = useForm104Store();
        store.setPeriod(2026, 7, 'annual');

        expect(store.periodOptions).toEqual([{ month: 1, label: 'Año 2026' }]);
    });

    it('guarda el cuestionario del paso 2 y refresca el borrador (F5-09b)', async () => {
        mockedPutJson.mockResolvedValueOnce({ data: payload.data });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await expect(store.saveProfile('company-1', { tourism: true })).resolves.toBe(true);

        expect(mockedPutJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/profile',
            { year: 2026, month: 9, period_kind: 'monthly', answers: { tourism: true } },
        );
        expect(store.draft).not.toBeNull();
        expect(store.savingProfile).toBe(false);
    });

    it('expone el error cuando el cuestionario no se puede guardar', async () => {
        mockedPutJson.mockRejectedValueOnce(new Error('La pregunta es obligatoria.'));

        const store = useForm104Store();

        await expect(store.saveProfile('company-1', {})).resolves.toBe(false);

        expect(store.lifecycleError).toBe('La pregunta es obligatoria.');
        expect(store.savingProfile).toBe(false);
    });

    it('guarda la declaración definitiva del 104 (F5-09g)', async () => {
        mockedPostJson.mockResolvedValueOnce({
            data: {
                id: 12,
                form_code: '104',
                year: 2026,
                month: 9,
                version: 1,
                status: 'approved',
                status_label: 'Aprobada',
                checksum: 'c'.repeat(64),
                supersedes_id: null,
                approved_at: '2026-12-13T10:00:00Z',
                filed_at: null,
                filed_reference: null,
                locked_at: '2026-12-13T10:00:00Z',
                created_at: '2026-12-13T10:00:00Z',
                updated_at: '2026-12-13T10:00:00Z',
                history: [],
                payload: payload.data,
            },
        });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await expect(store.finalizeDeclaration('company-1')).resolves.toBe(true);

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/finalize',
            { year: 2026, month: 9, period_kind: 'monthly' },
        );
        expect(store.declaration?.status).toBe('approved');
        expect(store.finalizing).toBe(false);
        expect(store.saveError).toBeNull();
    });

    it('expone el error cuando la declaración definitiva falla', async () => {
        mockedPostJson.mockRejectedValueOnce(new Error('La agregación del período no está completa.'));

        const store = useForm104Store();

        await expect(store.finalizeDeclaration('company-1')).resolves.toBe(false);

        expect(store.saveError).toBe('La agregación del período no está completa.');
        expect(store.finalizing).toBe(false);
    });
});

describe('useForm104Store · declaraciones previas', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        mockedGetJson.mockReset();
        mockedPostJson.mockReset();
        mockedPutJson.mockReset();
    });

    const summary = (overrides: Record<string, unknown> = {}) => ({
        id: 12,
        year: 2026,
        month: 9,
        period_kind: 'monthly',
        period_label: 'Septiembre 2026',
        version: 1,
        status: 'draft',
        status_label: 'Borrador',
        editable: true,
        tax_caused_cents: 15_000,
        total_cents: 15_000,
        checksum: 'a'.repeat(64),
        created_at: '2026-12-13T10:00:00Z',
        updated_at: '2026-12-13T10:00:00Z',
        approved_at: null,
        filed_at: null,
        filed_reference: null,
        ...overrides,
    });

    it('lista con filtros y pagina en el backend (F5-09b)', async () => {
        mockedGetJson.mockResolvedValueOnce({
            data: [summary()],
            meta: { current_page: 2, last_page: 3, per_page: 15, total: 31 },
        });

        const store = useForm104Store();
        store.declarationFilters.search = ' 2026 ';
        store.declarationFilters.year = 2026;
        store.declarationFilters.periodKind = 'semestral';
        store.declarationFilters.status = 'approved';

        await store.fetchDeclarations('company-1', 2);

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/declarations?page=2&per_page=15'
                + '&search=2026&year=2026&period_kind=semestral&status=approved',
        );
        expect(store.declarations).toHaveLength(1);
        expect(store.declarationsMeta?.total).toBe(31);
        expect(store.declarationsLoading).toBe(false);
        expect(store.declarationsError).toBeNull();
    });

    it('expone el error y vacía la tabla cuando la lista falla', async () => {
        mockedGetJson.mockRejectedValueOnce(new Error('Servicio no disponible'));

        const store = useForm104Store();

        await store.fetchDeclarations('company-1');

        expect(store.declarations).toEqual([]);
        expect(store.declarationsMeta).toBeNull();
        expect(store.declarationsError).toBe('Servicio no disponible');
        expect(store.declarationsLoading).toBe(false);
    });

    it('carga una declaración por id e hidrata la foto guardada', async () => {
        const declaration = {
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
            history: [],
            payload: payload.data,
        };

        mockedGetJson.mockResolvedValueOnce({ data: declaration });

        const store = useForm104Store();

        await expect(store.fetchDeclarationById('company-1', 12)).resolves.toEqual(declaration);

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/declarations/12',
        );

        store.hydrateDeclaration(declaration as never);

        expect(store.declaration?.status).toBe('approved');
        expect(store.draft?.period.year).toBe(2026);
        expect(store.declarationEditable).toBe(false);
    });

    it('carga la cobertura del borrador y de una declaración concreta', async () => {
        mockedGetJson.mockResolvedValueOnce({ data: { source: 'draft' } });
        mockedGetJson.mockResolvedValueOnce({ data: { source: 'declaration' } });

        const store = useForm104Store();
        store.setPeriod(2026, 9);

        await store.fetchCoverage('company-1');

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/coverage?year=2026&month=9&period_kind=monthly',
        );
        expect(store.coverage).toEqual({ source: 'draft' });
        expect(store.coverageLoading).toBe(false);

        await store.fetchCoverage('company-1', 7);

        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/form-104/declarations/7/coverage',
        );
        expect(store.declarationCoverage).toEqual({ source: 'declaration' });
    });

    it('guarda el error cuando falla la cobertura', async () => {
        mockedGetJson.mockRejectedValueOnce(new Error('Falla de red'));

        const store = useForm104Store();

        await store.fetchCoverage('company-1');

        expect(store.coverageError).toBe('Falla de red');
        expect(store.coverageLoading).toBe(false);
    });

    it('limpia los filtros de la tabla', () => {
        const store = useForm104Store();
        store.declarationFilters.search = '2026';
        store.declarationFilters.year = 2026;
        store.declarationFilters.periodKind = 'annual';
        store.declarationFilters.status = 'draft';

        store.resetDeclarationFilters();

        expect(store.declarationFilters).toEqual({
            search: '',
            year: null,
            periodKind: 'all',
            status: 'all',
        });
    });
});

describe('useForm104Store · exportaciones', () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        mockedGetJson.mockReset();
        mockedPostJson.mockReset();
        mockedPutJson.mockReset();
    });

    const exportResponse = (overrides: Record<string, unknown> = {}) => ({
        id: 'exp-1',
        declaration_id: 12,
        type: 'declaration_pdf',
        format: 'pdf',
        status: 'queued',
        filename: null,
        mime_type: null,
        size: null,
        checksum: null,
        error: null,
        expired: false,
        expires_at: null,
        download_url: null,
        created_at: '2026-12-29T10:00:00Z',
        updated_at: '2026-12-29T10:00:00Z',
        completed_at: null,
        ...overrides,
    });

    it('solicita la exportación y consulta el estado hasta completarla (F5-08)', async () => {
        mockedPostJson.mockResolvedValueOnce({ data: exportResponse() });
        mockedGetJson.mockResolvedValueOnce({
            data: exportResponse({
                status: 'completed',
                filename: '104-1790016919001-2026-09-v1.pdf',
                download_url: 'http://localhost/api/v1/exports/exp-1/download?signature=abc',
            }),
        });

        const store = useForm104Store();
        const result = await store.requestDeclarationExport('company-1', 12, 'pdf', { pollIntervalMs: 0 });

        expect(mockedPostJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/declarations/12/exports',
            { format: 'pdf' },
        );
        expect(mockedGetJson).toHaveBeenCalledWith(
            '/api/v1/companies/company-1/declarations/12/exports/exp-1',
        );
        expect(result?.status).toBe('completed');
        expect(result?.download_url).toContain('signature=abc');
        expect(store.exportingKey).toBeNull();
        expect(store.exportError).toBeNull();
    });

    it('expone el error legible cuando la exportación falla', async () => {
        mockedPostJson.mockResolvedValueOnce({
            data: exportResponse({ status: 'failed', error: 'Tipo de exportación no soportado.' }),
        });

        const store = useForm104Store();
        const result = await store.requestDeclarationExport('company-1', 12, 'xlsx', { pollIntervalMs: 0 });

        expect(result?.status).toBe('failed');
        expect(store.exportError).toBe('Tipo de exportación no soportado.');
        expect(store.exportingKey).toBeNull();
    });

    it('expone el error de la petición y libera el estado de carga', async () => {
        mockedPostJson.mockRejectedValueOnce(new Error('No tienes permiso para exportar.'));

        const store = useForm104Store();

        await expect(
            store.requestDeclarationExport('company-1', 12, 'pdf', { pollIntervalMs: 0 }),
        ).resolves.toBeNull();
        expect(store.exportError).toBe('No tienes permiso para exportar.');
        expect(store.exportingKey).toBeNull();

        store.clearExportError();
        expect(store.exportError).toBeNull();
    });

    it('avisa cuando el artefacto no queda listo a tiempo', async () => {
        mockedPostJson.mockResolvedValueOnce({ data: exportResponse() });
        mockedGetJson.mockResolvedValueOnce({ data: exportResponse({ status: 'processing' }) });

        const store = useForm104Store();
        const result = await store.requestDeclarationExport('company-1', 12, 'pdf', {
            pollIntervalMs: 0,
            maxAttempts: 1,
        });

        expect(result?.status).toBe('processing');
        expect(store.exportError).toContain('tardando');
        expect(store.exportingKey).toBeNull();
    });
});
