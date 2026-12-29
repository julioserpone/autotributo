import { createRouter, createWebHistory } from 'vue-router';

import { setUnauthorizedHandler } from '@/lib/api';
import { useAuthStore } from '@/stores/auth';
import { useCompanyStore } from '@/stores/company';

// Carga diferida de las vistas: cada página se descarga solo cuando se navega a
// ella. Reduce el bundle inicial y la memoria del navegador en la primera carga.
const DashboardPage = () => import('@/pages/DashboardPage.vue');
const ForgotPasswordPage = () => import('@/pages/ForgotPasswordPage.vue');
const CompaniesPage = () => import('@/pages/CompaniesPage.vue');
const InvitationsPage = () => import('@/pages/InvitationsPage.vue');
const AcceptInvitationPage = () => import('@/pages/AcceptInvitationPage.vue');
const ClassificationReviewPage = () => import('@/pages/ClassificationReviewPage.vue');
const FiscalDocumentInboxPage = () => import('@/pages/FiscalDocumentInboxPage.vue');
const IvaNatureRulesPage = () => import('@/pages/IvaNatureRulesPage.vue');
const FiscalFindingsPage = () => import('@/pages/FiscalFindingsPage.vue');
const FiscalSignoffsPage = () => import('@/pages/FiscalSignoffsPage.vue');
const PercentageTablesPage = () => import('@/pages/PercentageTablesPage.vue');
const Form104DeclarationsPage = () => import('@/pages/Form104DeclarationsPage.vue');
const Form104DeclarationViewPage = () => import('@/pages/Form104DeclarationViewPage.vue');
const Form104WizardPage = () => import('@/pages/Form104WizardPage.vue');
const Form104Page = () => import('@/pages/Form104Page.vue');
const Form103Page = () => import('@/pages/Form103Page.vue');
const Form102Page = () => import('@/pages/Form102Page.vue');
const LoginPage = () => import('@/pages/LoginPage.vue');
const NotFoundPage = () => import('@/pages/NotFoundPage.vue');
const ResetPasswordPage = () => import('@/pages/ResetPasswordPage.vue');
const SyncMonitorPage = () => import('@/pages/SyncMonitorPage.vue');
const TwoFactorChallengePage = () => import('@/pages/TwoFactorChallengePage.vue');
const TwoFactorSetupPage = () => import('@/pages/TwoFactorSetupPage.vue');

const router = createRouter({
    history: createWebHistory('/'),
    routes: [
        {
            path: '/login',
            name: 'login',
            component: LoginPage,
            meta: { public: true, title: 'Iniciar sesión' },
        },
        {
            path: '/forgot-password',
            name: 'forgot-password',
            component: ForgotPasswordPage,
            meta: { public: true, title: 'Recuperar contraseña' },
        },
        {
            path: '/reset-password',
            name: 'reset-password',
            component: ResetPasswordPage,
            meta: { public: true, title: 'Restablecer contraseña' },
        },
        {
            path: '/two-factor-challenge',
            name: 'two-factor-challenge',
            component: TwoFactorChallengePage,
            meta: { public: true, title: 'Verificación en dos pasos' },
        },
        {
            path: '/two-factor/setup',
            name: 'two-factor-setup',
            component: TwoFactorSetupPage,
            meta: { title: 'Seguridad' },
        },
        {
            path: '/',
            name: 'dashboard',
            component: DashboardPage,
            meta: { title: 'Panel' },
        },
        {
            path: '/companies',
            name: 'companies',
            component: CompaniesPage,
            meta: { title: 'Contribuyentes' },
        },
        {
            path: '/invitations',
            name: 'invitations',
            component: InvitationsPage,
            meta: { title: 'Equipo e invitaciones' },
        },
        {
            path: '/accept-invitation',
            name: 'accept-invitation',
            component: AcceptInvitationPage,
            meta: { public: true, title: 'Aceptar invitación' },
        },
        {
            path: '/fiscal_documents',
            name: 'fiscal_documents',
            component: FiscalDocumentInboxPage,
            meta: { title: 'Comprobantes', requiresCompany: true },
        },
        {
            path: '/iva-nature-rules',
            name: 'iva-nature-rules',
            component: IvaNatureRulesPage,
            meta: { title: 'Reglas de naturaleza IVA' },
        },
        {
            path: '/fiscal-findings',
            name: 'fiscal-findings',
            component: FiscalFindingsPage,
            meta: { title: 'Hallazgos fiscales', requiresCompany: true },
        },
        {
            path: '/fiscal-signoffs',
            name: 'fiscal-signoffs',
            component: FiscalSignoffsPage,
            meta: { title: 'Validación contable' },
        },
        {
            path: '/retention-tables',
            name: 'retention-tables',
            component: PercentageTablesPage,
            meta: { title: 'Tablas de retención', requiresCompany: false },
        },
        {
            path: '/classifications',
            name: 'classifications',
            component: ClassificationReviewPage,
            meta: { title: 'Revisión de clasificación', requiresCompany: true },
        },
        {
            // Entrada del 104: declaraciones previas con filtros. Desde aquí se
            // crea una nueva o se abre un borrador para editarlo.
            path: '/declarations/104',
            name: 'form-104',
            component: Form104DeclarationsPage,
            meta: { title: 'Formulario 104', requiresCompany: true },
        },
        {
            path: '/declarations/104/nueva',
            name: 'form-104-new',
            component: Form104WizardPage,
            meta: { title: 'Nueva declaración 104', requiresCompany: true },
        },
        {
            // Consulta de una declaración cerrada: foto guardada con la réplica
            // del formulario oficial en modo lectura, sin asistente.
            path: '/declarations/104/declaracion/:declarationId',
            name: 'form-104-declaration-view',
            component: Form104DeclarationViewPage,
            meta: { title: 'Declaración 104', requiresCompany: true },
        },
        {
            // Edición o consulta de un borrador: el asistente es el que permite
            // recorrer los pasos y modificar la declaración.
            path: '/declarations/104/borrador/:declarationId',
            name: 'form-104-declaration-edit',
            component: Form104WizardPage,
            meta: { title: 'Borrador 104', requiresCompany: true },
        },
        {
            // Vista plana con todos los casilleros del formulario calculado.
            // El asistente la enlaza como «Formulario calculado».
            path: '/declarations/104/datos',
            name: 'form-104-data',
            component: Form104Page,
            meta: { title: 'Formulario 104 · datos', requiresCompany: true },
        },
        {
            path: '/declarations/103',
            name: 'form-103',
            component: Form103Page,
            meta: { title: 'Formulario 103', requiresCompany: true },
        },
        {
            path: '/declarations/102',
            name: 'form-102',
            component: Form102Page,
            meta: { title: 'Formulario 102/101', requiresCompany: true },
        },
        {
            path: '/sync',
            name: 'sync',
            component: SyncMonitorPage,
            meta: { title: 'Sincronización', requiresCompany: true },
        },
        {
            path: '/:pathMatch(.*)*',
            name: 'not-found',
            component: NotFoundPage,
            meta: { public: true, title: 'No encontrado' },
        },
    ],
    scrollBehavior: () => ({ top: 0 }),
});

router.beforeEach(async (to) => {
    if (to.meta.public) {
        return true;
    }

    const auth = useAuthStore();

    // La sesión pudo caducar por inactividad mientras el usuario estaba en una
    // página: se revalida en cada navegación aunque el store conserve un
    // usuario en memoria. Si ya hay una comprobación en vuelo se espera a ella.
    if (!auth.loading) {
        await auth.fetchMe();
    }

    if (auth.user === null) {
        return { name: 'login', query: { redirect: to.fullPath } };
    }

    if (to.meta.requiresCompany === true) {
        const companyStore = useCompanyStore();

        if (!companyStore.loaded) {
            await companyStore.fetchCompanies();
        }

        if (companyStore.requiresTwoFactorSetup) {
            return { name: 'two-factor-setup' };
        }

        if (!companyStore.hasCompany) {
            return { name: 'companies', query: { onboarding: '1' } };
        }
    }

    return true;
});

/**
 * Sesión caducada por inactividad: cualquier petición que responda 401 lleva
 * al login y guarda la ruta donde estaba el usuario para volver tras ingresar.
 */
setUnauthorizedHandler(() => {
    const current = router.currentRoute.value;

    if (current.meta.public === true && current.name === 'login') {
        return;
    }

    void router.replace({
        name: 'login',
        query: { redirect: current.fullPath, expired: '1' },
    });
});

export default router;
