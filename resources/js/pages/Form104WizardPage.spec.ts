import { flushPromises, mount } from "@vue/test-utils";
import { createMemoryHistory, createRouter } from "vue-router";
import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";

import Form104WizardPage from "@/pages/Form104WizardPage.vue";
import { useForm104Store, type Form104Declaration } from "@/stores/form104";

const flags = {
  loaded: true,
  loading: false,
  hasCompany: false,
  activeCompany: null as { id: string; legal_name: string; iva_periodicity?: 'monthly' | 'semestral' } | null,
};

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
  const Empty = { template: "<div />" };

  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/declarations/104", name: "form-104", component: Empty },
      { path: "/declarations/104/nueva", name: "form-104-new", component: Form104WizardPage },
      {
        path: "/declarations/104/declaracion/:declarationId",
        name: "form-104-declaration-view",
        component: Empty,
      },
      {
        path: "/declarations/104/borrador/:declarationId",
        name: "form-104-declaration-edit",
        component: Form104WizardPage,
      },
      { path: "/declarations/104/datos", name: "form-104-data", component: Empty },
    ],
  });
}

function line(field: string, overrides: Record<string, unknown> = {}) {
  return {
    field,
    line_code: field,
    section: "ventas",
    group: "ventas",
    block: "resumen",
    column: "bruto",
    span: 1,
    row: 1,
    visible: true,
    label: `Casillero ${field}`,
    data_type: "amount",
    is_required: true,
    value_cents: 100_000,
    amount_cents: 100_000,
    base_cents: null,
    rate: null,
    applies_to: "ventas",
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

function draft(overrides: Record<string, unknown> = {}) {
  return {
    company: {
      public_id: "company-1",
      legal_name: "ACME C.A.",
      ruc: "1793212211001",
    },
    period: {
      form_code: "104",
      resolution: "NAC-DGERCGC16-00000210",
      year: 2026,
      month: 9,
      period_kind: "monthly",
      period_label: "Septiembre 2026",
      period_number: 9,
      from: "2026-09-01",
      to: "2026-09-30",
      ruleset: "FORM_104_V2025_02_CURRENT",
      ruleset_label: "Vigente desde 2025-02",
      status: "open",
      locked_at: null,
      computed_at: null,
      has_period: true,
      aggregation_status: "completed",
      aggregation_error: null,
      aggregated_at: null,
    },
    status: {
      draft: true,
      editable: false,
      source: "period_aggregates",
      requires_signoff: true,
      overrides_count: 0,
      notice: "Borrador derivado de los comprobantes importados.",
    },
    lines: [
      line("401", { label: "Ventas locales gravadas" }),
      line("601", { label: "Impuesto causado", value_cents: 15_000 }),
      line("699", { label: "Total impuesto a pagar", value_cents: 15_000 }),
      line("902", { label: "Total impuesto a pagar", value_cents: 15_000 }),
      line("999", { label: "Total pagado", value_cents: 15_000 }),
    ],
    proportionality: {
      sales_zero: 0,
      sales_general: 100_000,
      proportionality_factor: null,
      proportionality_complement: null,
      purchases_common_tax_to_credit: null,
    },
    previous_periods: [],
    findings: [],
    profile: {
      period_kind: "monthly",
      period_label: "Septiembre 2026",
      year: 2026,
      month: 9,
      source: "derived",
      confirmed: false,
      confirmed_at: null,
      confirmed_by: null,
      requires_answers: true,
      answers: {
        requires_values: true,
        has_sales: true,
        construction_materials: null,
      },
      questions: [
        {
          key: "requires_values",
          number: "1",
          parent: null,
          label: "¿Requiere informar valores?",
          help: "Se deduce del período.",
          position: 1,
          derived: true,
          suggested: false,
          suggestion: null,
          mandatory: false,
          editable: false,
          answer: true,
          answered: true,
        },
        {
          key: "tourism",
          number: "1.3",
          parent: "requires_values",
          label: "¿Realizó ventas turísticas?",
          help: "Habilita la tarifa variable.",
          position: 4,
          derived: false,
          suggested: true,
          suggestion: false,
          mandatory: false,
          editable: true,
          answer: false,
          answered: true,
        },
        {
          key: "construction_materials",
          number: "1.7",
          parent: "requires_values",
          label: "¿Opera con materiales de construcción?",
          help: "Habilita el bloque del 5 %.",
          position: 10,
          derived: false,
          suggested: false,
          suggestion: null,
          mandatory: true,
          editable: true,
          answer: null,
          answered: false,
        },
      ],
    },
    official_form: {
      form_code: "104",
      resolution: "NAC-DGERCGC16-00000210",
      groups: [
        {
          key: "ventas",
          title: "Ventas",
          visibility: null,
          blocks: [
            {
              key: "resumen",
              title: "Resumen de ventas",
              columns: ["bruto", "neto", "impuesto"],
              fields: ["401", "601", "699", "902", "999"],
            },
          ],
        },
      ],
      layout: [
        {
          key: "ventas",
          title: "Ventas",
          note: null,
          visibility: null,
          blocks: [
            {
              key: "resumen",
              title: "RESUMEN DE VENTAS Y OTRAS OPERACIONES DEL PERÍODO",
              kind: "single",
              columns: [{ key: "value", label: "", subtitle: null }],
              rows: [
                {
                  key: "ventas_gravadas",
                  label: "Ventas locales gravadas",
                  cells: ["401"],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
                {
                  key: "impuesto_causado",
                  label: "Impuesto causado",
                  cells: ["601"],
                  style: "normal",
                  hint: null,
                  bold: false,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
                {
                  key: "total_pagar_percepcion",
                  label: "Total impuesto a pagar por percepción",
                  cells: ["699"],
                  style: "total",
                  hint: null,
                  bold: true,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
                {
                  key: "total_pagar",
                  label: "Total impuesto a pagar",
                  cells: ["902"],
                  style: "total",
                  hint: null,
                  bold: true,
                  suggested: false,
                  indent: false,
                  muted: false,
                  hidden_unless_visible: false,
                },
                {
                  key: "total_pagado",
                  label: "Total pagado",
                  cells: ["999"],
                  style: "total",
                  hint: null,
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
      ],
      sections: [{ key: "ventas", title: "Resumen de ventas" }],
    },
    ...overrides,
  };
}

function savedDeclaration(overrides: Partial<Form104Declaration> = {}): Form104Declaration {
  return {
    id: 12,
    form_code: "104",
    year: 2026,
    month: 9,
    period_kind: "monthly",
    period_label: "Septiembre 2026",
    version: 1,
    status: "approved",
    status_label: "Aprobada",
    checksum: "a".repeat(64),
    supersedes_id: null,
    approved_at: "2026-12-13T10:00:00Z",
    filed_at: null,
    filed_reference: null,
    locked_at: "2026-12-13T10:00:00Z",
    created_at: "2026-12-13T10:00:00Z",
    updated_at: "2026-12-13T10:00:00Z",
    history: [
      {
        from_status: "draft",
        to_status: "approved",
        reason: null,
        user_name: "Contadora",
        created_at: "2026-12-13T10:00:00Z",
      },
    ],
    payload: draft() as never,
    ...overrides,
  };
}

function mountPage(
  router: ReturnType<typeof buildRouter>,
  pinia: ReturnType<typeof createPinia>,
) {
  return mount(Form104WizardPage, {
    global: {
      plugins: [pinia, router],
      stubs: { AppSidebar: true, UDashboardSearch: true },
    },
  });
}

function buttonWithText(wrapper: ReturnType<typeof mountPage>, text: string) {
  const button = wrapper.findAll("button").find((candidate) => candidate.text().includes(text));

  if (button === undefined) {
    throw new Error(`No se encontró el botón «${text}».`);
  }

  return button;
}

describe("Form104WizardPage", () => {
  let pinia: ReturnType<typeof createPinia>;

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    flags.loaded = true;
    flags.loading = false;
    flags.hasCompany = false;
    flags.activeCompany = null;
    window.sessionStorage.clear();
  });

  it("muestra el estado vacío cuando no hay empresas", async () => {
    const router = buildRouter();
    await router.push("/declarations/104/nueva");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    expect(wrapper.text()).toContain(
      "Sin un contribuyente activo no hay comprobantes que consolidar en el 104",
    );
  });

  it("bloquea el avance hasta que el período tiene agregados", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft({
      period: {
        ...draft().period,
        has_period: false,
        aggregation_status: "pending",
      },
    }) as never;

    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104/nueva");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    expect(wrapper.text()).toContain("El período aún no existe en la plataforma");

    const next = buttonWithText(wrapper, "Continuar");
    expect(next.attributes("disabled")).toBeDefined();
    expect(wrapper.text()).toContain("Período pendiente de agregación");
    expect(buttonWithText(wrapper, "Recalcular agregados")).toBeTruthy();

    // El stepper tampoco permite saltar al cuestionario.
    const triggers = wrapper.findAll('[data-slot="trigger"]');
    const disabled =
      triggers[1]?.attributes("disabled")
      ?? triggers[1]?.attributes("data-disabled")
      ?? triggers[1]?.attributes("aria-disabled");
    expect(disabled).toBeDefined();
  });

  it("toma la periodicidad de IVA del contribuyente como período por defecto", async () => {
    flags.hasCompany = true;
    flags.activeCompany = {
      id: "company-1",
      legal_name: "ACME C.A.",
      iva_periodicity: "semestral",
    };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;

    const fetchDraft = vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104/nueva");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    expect(store.periodKind).toBe("semestral");
    expect(store.month).toBe(7);
    expect(fetchDraft).toHaveBeenCalledWith("company-1");
    expect(wrapper.text()).toContain("Período fiscal");
  });

  it("recorre período, cuestionario, formulario y resumen", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;

    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);
    const saveProfile = vi
      .spyOn(store, "saveProfile")
      .mockImplementation(async (_companyId, answers) => {
        const current = store.draft as never as ReturnType<typeof draft>;
        store.draft = {
          ...current,
          profile: {
            ...current.profile,
            source: "confirmed",
            confirmed: true,
            requires_answers: false,
            answers: { ...current.profile.answers, ...answers },
          },
        } as never;

        return true;
      });
    const finalize = vi.spyOn(store, "finalizeDeclaration").mockResolvedValue(true);

    const router = buildRouter();
    await router.push("/declarations/104/nueva");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    // Paso 1: período fiscal.
    expect(wrapper.text()).toContain("Período fiscal");
    expect(wrapper.text()).toContain("Septiembre 2026");

    await buttonWithText(wrapper, "Continuar").trigger("click");
    await flushPromises();

    // Paso 2: las preguntas derivadas se muestran como automáticas y no se editan;
    // las de criterio usan switch.
    expect(wrapper.text()).toContain("¿Requiere informar valores?");
    expect(wrapper.text()).toContain("automática");
    expect(wrapper.text()).toContain("¿Opera con materiales de construcción?");
    expect(wrapper.text()).toContain("Automática: No");

    const switches = wrapper.findAll('[role="switch"]');
    expect(switches).toHaveLength(2);
    expect(saveProfile).not.toHaveBeenCalled();

    // La pregunta obligatoria parte en «No» y se activa con el switch.
    await switches[1]!.trigger("click");
    await flushPromises();
    await buttonWithText(wrapper, "Guardar respuestas y continuar").trigger("click");
    await flushPromises();

    expect(saveProfile).toHaveBeenCalledWith("company-1", {
      requires_values: true,
      tourism: false,
      construction_materials: true,
    });

    // Paso 3: acordeones con los casilleros visibles y botón de recálculo.
    expect(wrapper.text()).toContain("Formulario del 104");
    expect(wrapper.text()).toContain("Ventas");
    expect(wrapper.text()).toContain("Ventas locales gravadas");
    expect(buttonWithText(wrapper, "Recalcular agregados")).toBeTruthy();

    await buttonWithText(wrapper, "Continuar al resumen").trigger("click");
    await flushPromises();

    // Paso 4: resumen y guardado.
    expect(wrapper.text()).toContain("Resumen y guardado");
    expect(wrapper.text()).toContain("$150.00");

    await buttonWithText(wrapper, "Guardar definitiva").trigger("click");
    await flushPromises();

    expect(finalize).toHaveBeenCalledWith("company-1", "");
    expect(router.currentRoute.value.name).toBe("form-104");
    expect(router.currentRoute.value.query.saved).toBe("definitive");
    expect(window.sessionStorage.getItem("autotributo:form104:wizard:company-1:new")).toBeNull();
  });

  it("redirige una declaración cerrada a la vista de lectura", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    vi.spyOn(store, "fetchDeclarationById").mockResolvedValue(savedDeclaration());

    const router = buildRouter();
    await router.push("/declarations/104/borrador/12");
    await router.isReady();

    mountPage(router, pinia);
    await flushPromises();

    expect(router.currentRoute.value.name).toBe("form-104-declaration-view");
    expect(router.currentRoute.value.params.declarationId).toBe("12");
    expect(window.sessionStorage.getItem("autotributo:form104:wizard:company-1:12")).toBeNull();
  });

  it("abre un borrador en modo edición", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.draft = draft() as never;

    vi.spyOn(store, "fetchDeclarationById").mockResolvedValue(
      savedDeclaration({ status: "draft", status_label: "Borrador" }),
    );
    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104/borrador/12");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    expect(wrapper.text()).not.toContain("Esta declaración ya está cerrada");
    expect(buttonWithText(wrapper, "Continuar").attributes("disabled")).toBeUndefined();
  });

  it("consulta un borrador en modo lectura sin permitir guardar", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    vi.spyOn(store, "fetchDeclarationById").mockResolvedValue(
      savedDeclaration({ status: "draft", status_label: "Borrador" }),
    );

    const router = buildRouter();
    await router.push("/declarations/104/borrador/12?mode=view");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    expect(wrapper.text()).toContain("Esta declaración ya está cerrada");
    expect(wrapper.text()).toContain("Borrador");
    expect(buttonWithText(wrapper, "Editar borrador")).toBeTruthy();

    await buttonWithText(wrapper, "Continuar").trigger("click");
    await buttonWithText(wrapper, "Continuar").trigger("click");
    await buttonWithText(wrapper, "Continuar").trigger("click");
    await flushPromises();

    expect(wrapper.text()).toContain("Historial");
    expect(wrapper.text()).toContain("Volver a declaraciones");
    expect(wrapper.findAll("button").some((button) => button.text().includes("Guardar definitiva"))).toBe(false);
  });



  it("restaura paso, período y respuestas del cuestionario tras refrescar", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    window.sessionStorage.setItem(
      "autotributo:form104:wizard:company-1:new",
      JSON.stringify({
        step: "questions",
        year: 2026,
        month: 9,
        period_kind: "monthly",
        answers: { tourism: false, construction_materials: true },
        change_reason: "",
      }),
    );

    const store = useForm104Store();
    store.setPeriod(2025, 1);
    store.draft = draft() as never;

    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchCoverage").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104/nueva");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    expect(store.year).toBe(2026);
    expect(store.month).toBe(9);
    expect(store.periodKind).toBe("monthly");
    expect(wrapper.text()).toContain("Guardar respuestas y continuar");
    expect(wrapper.find('[data-question="construction_materials"]').text()).toContain("Sí");
  });

  it("persiste el avance del asistente mientras se completa", async () => {
    flags.hasCompany = true;
    flags.activeCompany = { id: "company-1", legal_name: "ACME C.A." };

    const store = useForm104Store();
    store.setPeriod(2026, 9);
    store.draft = draft() as never;

    vi.spyOn(store, "fetchDraft").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchDeclaration").mockResolvedValue(undefined);
    vi.spyOn(store, "fetchCoverage").mockResolvedValue(undefined);

    const router = buildRouter();
    await router.push("/declarations/104/nueva");
    await router.isReady();

    const wrapper = mountPage(router, pinia);
    await flushPromises();

    await buttonWithText(wrapper, "Continuar").trigger("click");
    await flushPromises();

    const switches = wrapper.findAll('[role="switch"]');
    await switches[1]!.trigger("click");
    await flushPromises();

    const saved = JSON.parse(
      window.sessionStorage.getItem("autotributo:form104:wizard:company-1:new") ?? "null",
    ) as { step: string; answers: Record<string, boolean> } | null;

    expect(saved?.step).toBe("questions");
    expect(saved?.answers.construction_materials).toBe(true);
  });
});
