import { mount } from "@vue/test-utils";
import { createMemoryHistory, createRouter } from "vue-router";
import { createPinia, setActivePinia } from "pinia";
import { nextTick } from "vue";
import { beforeEach, describe, expect, it, vi } from "vitest";

import Form104Page from "@/pages/Form104Page.vue";
import { useForm104Store } from "@/stores/form104";

const flags = {
  loaded: true,
  loading: false,
  hasCompany: false,
  activeCompany: null as { id: string; legal_name: string } | null,
};

/** Doble plano del store de empresas: la plantilla lee banderas sin reactividad. */
const companyStoreMock = {
  get loaded() {
    return flags.loaded;
  },
  get loading() {
    return flags.loading;
  },
  get hasCompany() {
    return flags.hasCompany;
  },
  get activeCompany() {
    return flags.activeCompany;
  },
  fetchCompanies: vi.fn(async () => undefined),
};

vi.mock("@/stores/company", () => ({
  useCompanyStore: () => companyStoreMock,
}));

function buildRouter() {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/declarations/104", name: "form-104", component: Form104Page },
      {
        path: "/fiscal-findings",
        name: "fiscal-findings",
        component: { template: "<div />" },
      },
      {
        path: "/fiscal-documents",
        name: "fiscal_documents",
        component: { template: "<div />" },
      },
      {
        path: "/companies",
        name: "companies",
        component: { template: "<div />" },
      },
    ],
  });
}

function mountPage(
  router: ReturnType<typeof buildRouter>,
  pinia: ReturnType<typeof createPinia>,
) {
  return mount(Form104Page, {
    global: {
      plugins: [pinia, router],
      stubs: { AppSidebar: true, UDashboardSearch: true },
    },
  });
}

function draft(overrides: Record<string, unknown> = {}) {
  return {
    company: {
      public_id: "company-1",
      legal_name: "ACME C.A.",
      ruc: "1790012345001",
    },
    period: {
      form_code: "104",
      resolution: "NAC-DGERCGC16-00000210",
      year: 2026,
      month: 9,
      from: "2026-09-01",
      to: "2026-09-30",
      ruleset: "FORM_104_V2025_02_CURRENT",
      ruleset_label: "Vigente desde 2025-02 (5 % en ventas y compras)",
      status: "open" as string | null,
      locked_at: null,
      computed_at: null as string | null,
      has_period: true,
      aggregation_status: "completed" as string,
      aggregation_error: null as string | null,
      aggregated_at: null as string | null,
    },
    status: {
      draft: true,
      editable: false,
      source: "period_aggregates",
      requires_signoff: true,
      notice: "Borrador derivado de los comprobantes importados.",
    },
    lines: [
      {
        field: "401",
        line_code: "401",
        section: "ventas",
        label: "Ventas locales gravadas tarifa diferente de cero",
        data_type: "amount",
        is_required: true,
        value_cents: 1_000_000,
        amount_cents: 1_000_000,
        base_cents: null,
        rate: null,
        applies_to: "ventas",
        sources: [
          {
            type: "fiscal_documents",
            key: "ventas",
            label: "Ver comprobantes de venta del período",
            filter: { date_from: "2026-09-01", date_to: "2026-09-30" },
          },
        ],
        requires_signoff: false,
        unavailable: false,
        manual: false,
        note: null,
      },
      {
        field: "429",
        line_code: "429",
        section: "ventas",
        label: "Total impuesto generado",
        data_type: "amount",
        is_required: true,
        value_cents: 150_000,
        amount_cents: 150_000,
        base_cents: null,
        rate: null,
        applies_to: "ventas",
        sources: [],
        requires_signoff: false,
        unavailable: false,
        manual: false,
        note: null,
      },
      {
        field: "529",
        line_code: "529",
        section: "compras",
        label: "Total IVA generado en adquisiciones y pagos",
        data_type: "amount",
        is_required: false,
        value_cents: 60_000,
        amount_cents: 60_000,
        base_cents: null,
        rate: null,
        applies_to: "compras",
        sources: [],
        requires_signoff: false,
        unavailable: false,
        manual: false,
        note: null,
      },
      {
        field: "564",
        line_code: "564",
        section: "compras",
        label: "Crédito tributario aplicable en este período",
        data_type: "amount",
        is_required: true,
        value_cents: 50_000,
        amount_cents: 50_000,
        base_cents: null,
        rate: null,
        applies_to: "compras",
        sources: [],
        requires_signoff: true,
        unavailable: false,
        manual: false,
        note: null,
      },
      {
        field: "799",
        line_code: "799",
        section: "retencion",
        label: "Total impuesto retenido",
        data_type: "amount",
        is_required: true,
        value_cents: 10_000,
        amount_cents: 10_000,
        base_cents: null,
        rate: null,
        applies_to: "compras",
        sources: [],
        requires_signoff: false,
        unavailable: false,
        manual: false,
        note: null,
      },
      {
        field: "890",
        line_code: "890",
        section: "pago",
        label: "Pago previo",
        data_type: "amount",
        is_required: false,
        value_cents: null,
        amount_cents: null,
        base_cents: null,
        rate: null,
        applies_to: "manual",
        sources: [],
        requires_signoff: false,
        unavailable: true,
        manual: true,
        note: "Dato que no proviene de comprobantes.",
      },
    ],
    proportionality: {
      sales_zero: 0,
      sales_general: 1_000_000,
      proportionality_factor: "0.000000",
      proportionality_complement: "1.000000",
      purchases_common_tax_to_credit: 60_000,
    },
    previous_periods: [],
    findings: [] as {
      code: string;
      label: string;
      severity: string;
      total: number;
    }[],
    official_form: {
      form_code: "104",
      resolution: "NAC-DGERCGC16-00000210",
      layout: [
        {
          key: "ventas",
          title: "VENTAS",
          note: null,
          visibility: null,
          blocks: [
            {
              key: "resumen",
              title: "RESUMEN DE VENTAS Y OTRAS OPERACIONES DEL PERÍODO QUE DECLARA",
              kind: "table",
              columns: [
                { key: "bruto", label: "VALOR BRUTO", subtitle: null },
                { key: "neto", label: "VALOR NETO", subtitle: "(VALOR BRUTO - N/C)" },
                { key: "impuesto", label: "IMPUESTO GENERADO", subtitle: null },
              ],
              rows: [
                {
                  key: "ventas_locales_gravadas",
                  label: "Ventas locales (excluye activos fijos) gravadas tarifa diferente de cero",
                  cells: ["401", null, null],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
                {
                  key: "ventas_activos_gravadas",
                  label: "Ventas de activos fijos gravadas tarifa diferente de cero",
                  cells: ["402", null, null],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: true,
                  hidden_unless_visible: false,
                },
                {
                  key: "total_ventas",
                  label: "TOTAL VENTAS Y OTRAS OPERACIONES",
                  cells: [null, null, "429"],
                  style: "total",
                  hint: "(401+409)",
                  bold: true,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
              ],
            },
          ],
        },
        {
          key: "compras",
          title: "COMPRAS",
          note: null,
          visibility: null,
          blocks: [
            {
              key: "adquisiciones",
              title: "RESUMEN DE ADQUISICIONES Y PAGOS",
              kind: "single",
              columns: [{ key: "value", label: "", subtitle: null }],
              rows: [
                {
                  key: "iva_compras",
                  label: "IVA generado en adquisiciones y pagos",
                  cells: ["529"],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
                {
                  key: "credito_tributario",
                  label: "Crédito tributario aplicable en este período",
                  cells: ["564"],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
              ],
            },
          ],
        },
        {
          key: "retenciones",
          title: "RETENCIONES",
          note: null,
          visibility: null,
          blocks: [
            {
              key: "agente_retencion",
              title: "AGENTE DE RETENCIÓN DEL IMPUESTO AL VALOR AGREGADO",
              kind: "single",
              columns: [{ key: "value", label: "", subtitle: null }],
              rows: [
                {
                  key: "total_retenido",
                  label: "TOTAL IMPUESTO RETENIDO",
                  cells: ["799"],
                  style: "subtotal",
                  hint: "(721+723)",
                  bold: true,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
              ],
            },
          ],
        },
        {
          key: "pago",
          title: "TOTAL CONSOLIDADO Y PAGO",
          note: null,
          visibility: null,
          blocks: [
            {
              key: "pago",
              title: null,
              kind: "single",
              columns: [{ key: "value", label: "", subtitle: null }],
              rows: [
                {
                  key: "pago_previo",
                  label: "Pago previo",
                  cells: ["890"],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
              ],
            },
          ],
        },
      ],
      sections: [
        {
          key: "ventas",
          title: "Resumen de ventas y otras operaciones del período",
        },
        { key: "compras", title: "Resumen de adquisiciones y pagos" },
        { key: "retencion", title: "Agente de retención del IVA" },
        { key: "pago", title: "Total consolidado y pago" },
      ],
    },
    ...overrides,
  };
}

describe("Form104Page", () => {
  let pinia: ReturnType<typeof createPinia>;

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    flags.loaded = true;
    flags.loading = false;
    flags.hasCompany = false;
    flags.activeCompany = null;
  });

  it("muestra el estado vacío cuando no hay empresas", async () => {
    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);

    expect(wrapper.text()).toContain(
      "Sin empresas no hay comprobantes que consolidar en el 104",
    );
  });

  it("pide el borrador de la empresa activa y pinta las secciones del formulario", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;

    const fetchSpy = vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(fetchSpy).toHaveBeenCalledWith("company-1");
    expect(wrapper.text()).toContain("ACME C.A.");
    expect(wrapper.text()).toContain("NAC-DGERCGC16-00000210");
    expect(wrapper.text()).toContain(
      "RESUMEN DE VENTAS Y OTRAS OPERACIONES DEL PERÍODO QUE DECLARA",
    );
    expect(wrapper.text()).toContain("TOTAL CONSOLIDADO Y PAGO");
    expect(wrapper.text()).toContain("Borrador, no una declaración");
    // La grilla replica el SRI: cifras con dos decimales y códigos de casillero.
    expect(wrapper.text()).toContain("10,000.00");
    expect(wrapper.text()).toContain("1,500.00");
    expect(wrapper.text()).toContain("TOTAL VENTAS Y OTRAS OPERACIONES");
    expect(wrapper.text()).toContain("401");
    expect(wrapper.text()).toContain("429");
    // Las filas grises del SRI (casilleros bloqueados) se mantienen visibles.
    expect(wrapper.find(".bg-\\[\\#eaeaea\\]").exists()).toBe(true);
  });

  it("muestra la versión guardada del borrador (F5-02)", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;
    store.declaration = {
      id: 10,
      form_code: "104",
      year: 2026,
      month: 9,
      version: 1,
      status: "draft",
      status_label: "Borrador",
      checksum: "a".repeat(64),
      supersedes_id: null,
      approved_at: null,
      filed_at: null,
      filed_reference: null,
      locked_at: null,
      created_at: "2026-11-30T10:00:00Z",
      updated_at: "2026-11-30T10:00:00Z",
      history: [],
      payload: draft(),
    } as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.text()).toContain("Declaración guardada · versión 1");
    expect(wrapper.text()).toContain("Guardar borrador");
  });

  it("acopla el resumen al scroll y lo devuelve a su tarjeta al volver arriba (F5-05)", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);

    const rect = (top: number) =>
      ({
        top,
        bottom: top + 64,
        left: 0,
        right: 800,
        width: 800,
        height: 64,
        x: 0,
        y: top,
        toJSON: () => ({}),
      }) as DOMRect;

    const dispatchScroll = (element: Element): void => {
      window.dispatchEvent(new Event("scroll"));

      let node: Element | null = element.parentElement;

      while (node !== null) {
        node.dispatchEvent(new Event("scroll"));
        node = node.parentElement;
      }
    };

    // Sin scroll, el resumen conserva su tarjeta gris.
    wrapper.find("article").element.getBoundingClientRect = () => rect(120);
    await new Promise((resolve) => setTimeout(resolve, 0));

    const article = wrapper.find("article");
    expect(article.exists()).toBe(true);
    expect(article.classes()).toContain("bg-elevated/50");

    article.element.getBoundingClientRect = () => rect(0);
    dispatchScroll(article.element);
    await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));
    await nextTick();

    expect(wrapper.find("article").classes()).toContain("bg-elevated");
    expect(wrapper.find("article").classes()).toContain("-mx-4");
    expect(wrapper.find("article").classes()).toContain("-translate-y-4");
    expect(wrapper.find("article").classes()).not.toContain("rounded-lg");

    wrapper.find("article").element.getBoundingClientRect = () => rect(120);
    dispatchScroll(wrapper.find("article").element);
    await new Promise((resolve) => requestAnimationFrame(() => resolve(null)));
    await nextTick();

    expect(wrapper.find("article").classes()).toContain("bg-elevated/50");
  });

  it("muestra el ciclo de vida de la declaración (F5-05)", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;
    store.declaration = {
      id: 10,
      form_code: "104",
      year: 2026,
      month: 9,
      version: 2,
      status: "in_review",
      status_label: "En revisión",
      checksum: "b".repeat(64),
      supersedes_id: null,
      approved_at: null,
      filed_at: null,
      filed_reference: null,
      locked_at: null,
      created_at: "2026-11-30T10:00:00Z",
      updated_at: "2026-11-30T10:00:00Z",
      history: [
        {
          from_status: null,
          to_status: "draft",
          reason: "Se corrigió una retención.",
          user_name: "Contadora",
          created_at: "2026-11-30T10:00:00Z",
        },
        {
          from_status: "draft",
          to_status: "in_review",
          reason: null,
          user_name: "Contadora",
          created_at: "2026-11-30T11:00:00Z",
        },
      ],
      payload: draft(),
    } as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.text()).toContain("Ciclo de vida de la declaración");
    expect(wrapper.text()).toContain("En revisión");
    expect(wrapper.text()).toContain("Aprobar");
    expect(wrapper.text()).toContain("Solicitar cambios");
    expect(wrapper.text()).toContain("Motivo del cambio");
    expect(wrapper.text()).toContain("Se corrigió una retención.");
    // El historial usa el diccionario en español, sin identificadores crudos.
    expect(wrapper.text()).toContain("Borrador → En revisión");
    expect(wrapper.text()).not.toContain("in_review");
    // El resumen de la empresa y el período queda fijo bajo la cabecera.
    expect(wrapper.find("article.sticky").exists()).toBe(true);
    expect(wrapper.text()).toContain("IVA del período con los casilleros del formulario oficial del SRI.");
    // Los avisos van debajo del resumen, no encima.
    const html = wrapper.html();
    expect(html.indexOf("ACME C.A.")).toBeLessThan(html.indexOf("Borrador, no una declaración"));
  });

  it("avisa de los hallazgos abiertos que bloquean el cierre", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.draft = draft({
      findings: [
        {
          code: "TOTALS_MISMATCH",
          label: "TOTALS_MISMATCH",
          severity: "critical",
          total: 3,
        },
      ],
    }) as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.text()).toContain("3 hallazgo(s) abierto(s) en el período");
  });

  it("explica cuando el período no tiene comprobantes procesados", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.draft = draft({
      period: { ...draft().period, has_period: false, status: null },
    }) as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.text()).toContain("Período sin comprobantes procesados");
  });

  it("ofrece confirmar casilleros cuando el período está abierto", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft({
      status: { ...draft().status, editable: true, overrides_count: 0 },
    }) as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.find('button[aria-label*="Confirmar el casillero 401"]').exists()).toBe(true);
  });

  it("no ofrece confirmar casilleros cuando el período está cerrado", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft({
      status: { ...draft().status, editable: false },
    }) as never;
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.find('button[aria-label*="Confirmar el casillero 401"]').exists()).toBe(false);
  });

  it("muestra el error de carga con opción de reintentar", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.error = "No se pudo cargar el borrador del 104.";
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(wrapper.text()).toContain("No se pudo cargar el formulario");
    expect(wrapper.text()).toContain("No se pudo cargar el borrador del 104.");
    expect(wrapper.text()).toContain("Reintentar");
  });
});
