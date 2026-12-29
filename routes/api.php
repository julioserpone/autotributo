<?php

declare(strict_types=1);

use App\Domain\Sri\Http\Controllers\SriRobotCallbackController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BroadcastingAuthController;
use App\Http\Controllers\Api\V1\ClassificationController;
use App\Http\Controllers\Api\V1\ClassificationRuleController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeclarationExportController;
use App\Http\Controllers\Api\V1\EconomicActivityCodeController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\FiscalCatalogController;
use App\Http\Controllers\Api\V1\FiscalDocumentController;
use App\Http\Controllers\Api\V1\FiscalDocumentItemIvaNatureController;
use App\Http\Controllers\Api\V1\FiscalFindingController;
use App\Http\Controllers\Api\V1\FiscalSignoffController;
use App\Http\Controllers\Api\V1\Form102Controller;
use App\Http\Controllers\Api\V1\Form103Controller;
use App\Http\Controllers\Api\V1\Form104Controller;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\IvaNatureRuleController;
use App\Http\Controllers\Api\V1\ManualFiscalDocumentController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\PeriodAggregateController;
use App\Http\Controllers\Api\V1\RealtimeStatusController;
use App\Http\Controllers\Api\V1\RetentionLineController;
use App\Http\Controllers\Api\V1\RetentionRateTableController;
use App\Http\Controllers\Api\V1\SriCredentialController;
use App\Http\Controllers\Api\V1\SyncRunController;
use App\Http\Controllers\Api\V1\TwoFactorController;
use Illuminate\Support\Facades\Route;

// El health check no exige tenant: sirve para liveness/readiness antes de
// que el provisionador haya creado el estudio por defecto.
Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class)->name('api.v1.health');

    // Callback firmado del robot SRI (F2-04). No usa sesión ni contexto de
    // tenant: la autenticación es la firma HMAC verificada por el middleware.
    Route::post('/webhooks/sri-robot', SriRobotCallbackController::class)
        ->middleware('sri.callback')
        ->name('api.v1.webhooks.sri-robot');
});

// Autenticación por sesión (F1-03). `web` aporta la sesión y CSRF; el
// contexto de tenant se inicializa para que los scopes globales funcionen.
Route::middleware(['web', 'tenant.context', 'tenant.active'])
    ->prefix('v1/auth')
    ->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])
            ->name('api.v1.auth.login');
        Route::post('/logout', [AuthController::class, 'logout'])
            ->middleware('auth')
            ->name('api.v1.auth.logout');
        Route::get('/me', [AuthController::class, 'me'])
            ->middleware('auth')
            ->name('api.v1.auth.me');

        Route::post('/password', [AuthController::class, 'changePassword'])
            ->middleware('auth')
            ->name('api.v1.auth.password');
        Route::get('/sessions', [AuthController::class, 'sessions'])
            ->middleware('auth')
            ->name('api.v1.auth.sessions.index');
        Route::delete('/sessions/{session}', [AuthController::class, 'revokeSession'])
            ->middleware('auth')
            ->name('api.v1.auth.sessions.destroy');
        Route::get('/login-history', [AuthController::class, 'loginHistory'])
            ->middleware('auth')
            ->name('api.v1.auth.login-history');

        Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])
            ->name('api.v1.auth.forgot-password');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])
            ->name('api.v1.auth.reset-password');

        Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])
            ->middleware('auth')
            ->name('api.v1.auth.verification.send');
        Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware(['auth', 'signed', 'throttle:6,1'])
            ->name('verification.verify');

        Route::post('/two-factor/enable', [TwoFactorController::class, 'enable'])
            ->middleware('auth')
            ->name('api.v1.auth.two-factor.enable');
        Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm'])
            ->middleware('auth')
            ->name('api.v1.auth.two-factor.confirm');
        Route::post('/two-factor/disable', [TwoFactorController::class, 'disable'])
            ->middleware('auth')
            ->name('api.v1.auth.two-factor.disable');
        Route::post('/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])
            ->middleware('auth')
            ->name('api.v1.auth.two-factor.recovery-codes');
        Route::post('/two-factor/challenge', [TwoFactorController::class, 'challenge'])
            ->name('api.v1.auth.two-factor.challenge');

        Route::post('/invitations', [InvitationController::class, 'store'])
            ->middleware('auth')
            ->name('api.v1.invitations.store');
        Route::get('/invitations/validate', [InvitationController::class, 'validate'])
            ->name('api.v1.invitations.validate');
        Route::post('/invitations/accept', [InvitationController::class, 'accept'])
            ->name('api.v1.invitations.accept');
    });

// Rutas de negocio tenant-aware. `web` aporta la sesión y CSRF; el contexto
// se inicializa antes de resolver el route model binding para que el scope
// global aplique también a `{company}`.
Route::middleware(['web', 'tenant.context', 'tenant.active', 'auth', '2fa.setup'])
    ->prefix('v1')
    ->group(function (): void {
        Route::apiResource('companies', CompanyController::class)
            ->names('api.v1.companies');

        // Bandeja de comprobantes (F4-05): listado paginado por cursor con
        // filtros y detalle con líneas, impuestos y retenciones.
        Route::get('fiscal_documents', [FiscalDocumentController::class, 'index'])
            ->name('api.v1.fiscal_documents.index');
        Route::get('fiscal_documents/{fiscal_document:public_id}', [FiscalDocumentController::class, 'show'])
            ->name('api.v1.fiscal_documents.show');
        Route::get(
            'fiscal_documents/{fiscal_document:public_id}/retentions/{retention_line}/supporting-document',
            [FiscalDocumentController::class, 'supportingDocument'],
        )->name('api.v1.fiscal_documents.supporting_document');
        Route::patch(
            'fiscal_documents/{fiscal_document:public_id}/retentions/{retention_line}',
            [RetentionLineController::class, 'update'],
        )->name('api.v1.fiscal_documents.retentions.update');
        Route::get('fiscal_documents/{fiscal_document:public_id}/ride', [FiscalDocumentController::class, 'ride'])
            ->name('api.v1.fiscal_documents.ride');
        Route::patch(
            'fiscal_documents/{fiscal_document:public_id}/items/{line_number}/iva-nature',
            [FiscalDocumentItemIvaNatureController::class, 'update'],
        )->whereNumber('line_number')->name('api.v1.fiscal_documents.items.iva_nature.update');
        Route::delete(
            'fiscal_documents/{fiscal_document:public_id}/items/{line_number}/iva-nature',
            [FiscalDocumentItemIvaNatureController::class, 'destroy'],
        )->name('api.v1.fiscal_documents.items.iva_nature.destroy');

        Route::post(
            'fiscal_documents/{fiscal_document:public_id}/items/iva-nature/bulk',
            [FiscalDocumentItemIvaNatureController::class, 'bulk'],
        )->name('api.v1.fiscal_documents.items.iva_nature.bulk');

        // Reglas explícitas de naturaleza IVA definidas por el contador
        // (F5-09c): consulta con `fiscal_documents.view`; gestión con
        // `rules.manage`; aplicar solo afecta líneas pendientes abiertas.
        Route::get('iva-nature-rules', [IvaNatureRuleController::class, 'index'])
            ->name('api.v1.iva-nature-rules.index');
        Route::post('iva-nature-rules', [IvaNatureRuleController::class, 'store'])
            ->name('api.v1.iva-nature-rules.store');
        Route::post('iva-nature-rules/{iva_nature_rule}/apply', [IvaNatureRuleController::class, 'apply'])
            ->name('api.v1.iva-nature-rules.apply');
        Route::delete('iva-nature-rules/{iva_nature_rule}', [IvaNatureRuleController::class, 'destroy'])
            ->name('api.v1.iva-nature-rules.destroy');

        Route::get('companies/{company}/period-aggregates', [PeriodAggregateController::class, 'index'])
            ->name('api.v1.companies.period_aggregates.index');

        // Recálculo de agregados bajo demanda (F5-07d). Es la vía que usa el
        // botón «Recalcular» del 104 cuando la sincronización dejó el período
        // sin agregados o cuando se corrigieron datos a mano.
        Route::post('companies/{company}/period-aggregates/recompute', [PeriodAggregateController::class, 'recompute'])
            ->name('api.v1.companies.period_aggregates.recompute');

        // Panel tributario (F5-01b): IVA ventas/compras, retenciones, top
        // proveedores y hallazgos del período. F4-08 lo consume.
        Route::get('dashboard', [DashboardController::class, 'index'])
            ->name('api.v1.dashboard.index');
        Route::get('companies/{company}/dashboard', [DashboardController::class, 'show'])
            ->name('api.v1.companies.dashboard.show');

        // Borrador del Formulario 104 (F4-09): casilleros derivados de los
        // agregados del período, con drill-down a la bandeja. El contador puede
        // confirmar un casillero mientras el período esté abierto; la
        // declaración real y su ciclo de vida son de F5-02/F5-05.
        Route::get('form-104', [Form104Controller::class, 'index'])
            ->name('api.v1.form-104.index');
        Route::get('companies/{company}/form-104', [Form104Controller::class, 'show'])
            ->name('api.v1.companies.form-104.show');
        Route::get('companies/{company}/form-104/coverage', [Form104Controller::class, 'coverage'])
            ->name('api.v1.companies.form-104.coverage');

        // Overrides manuales del 104: cada casillero confirmado exige motivo y
        // devuelve el borrador recalculado.
        Route::put('companies/{company}/form-104/overrides/{lineCode}', [Form104Controller::class, 'saveOverride'])
            ->where('lineCode', '[0-9]{3,4}')
            ->name('api.v1.companies.form-104.overrides.save');
        Route::delete('companies/{company}/form-104/overrides/{lineCode}', [Form104Controller::class, 'deleteOverride'])
            ->where('lineCode', '[0-9]{3,4}')
            ->name('api.v1.companies.form-104.overrides.delete');

        // Declaración persistida y versionada del 104 (F5-02). El POST genera o
        // regenera el borrador; el GET devuelve la última versión guardada.
        Route::get('companies/{company}/form-104/declarations', [Form104Controller::class, 'declarationIndex'])
            ->name('api.v1.companies.form-104.declarations.index');
        Route::get('companies/{company}/form-104/declarations/{declaration}', [Form104Controller::class, 'declarationShow'])
            ->name('api.v1.companies.form-104.declarations.show');
        Route::get('companies/{company}/form-104/declarations/{declaration}/coverage', [Form104Controller::class, 'declarationCoverage'])
            ->name('api.v1.companies.form-104.declarations.coverage');
        Route::get('companies/{company}/form-104/declaration', [Form104Controller::class, 'declaration'])
            ->name('api.v1.companies.form-104.declaration');
        Route::post('companies/{company}/form-104', [Form104Controller::class, 'store'])
            ->name('api.v1.companies.form-104.store');

        // Cuestionario del paso 2 (F5-09b): respuestas derivadas de los
        // comprobantes y confirmación del perfil del período.
        Route::get('companies/{company}/form-104/profile', [Form104Controller::class, 'profile'])
            ->name('api.v1.companies.form-104.profile');
        Route::put('companies/{company}/form-104/profile', [Form104Controller::class, 'saveProfile'])
            ->name('api.v1.companies.form-104.profile.save');

        // Guardado definitivo (F5-09g): encadena revisión y aprobación para
        // dejar la declaración bloqueada sin saltarse el ciclo de vida.
        Route::post('companies/{company}/form-104/finalize', [Form104Controller::class, 'finalize'])
            ->name('api.v1.companies.form-104.finalize');

        // Ciclo de vida de la declaración (F5-05). Aprobar y presentar
        // congelan el contenido; corregir exige una versión nueva con motivo.
        Route::post('companies/{company}/form-104/{declaration}/submit', [Form104Controller::class, 'submit'])
            ->name('api.v1.companies.form-104.submit');
        Route::post('companies/{company}/form-104/{declaration}/request-changes', [Form104Controller::class, 'requestChanges'])
            ->name('api.v1.companies.form-104.request-changes');
        Route::post('companies/{company}/form-104/{declaration}/approve', [Form104Controller::class, 'approve'])
            ->name('api.v1.companies.form-104.approve');
        Route::post('companies/{company}/form-104/{declaration}/file', [Form104Controller::class, 'file'])
            ->name('api.v1.companies.form-104.file');

        Route::get('companies/{company}/form-104/{declaration}/reconciliation', [Form104Controller::class, 'reconciliation'])
            ->name('api.v1.companies.form-104.reconciliation');

        // Formulario 102/101 (F5-04).
        Route::get('companies/{company}/form-102', [Form102Controller::class, 'show'])
            ->name('api.v1.companies.form-102.show');
        Route::get('companies/{company}/form-102/declaration', [Form102Controller::class, 'declaration'])
            ->name('api.v1.companies.form-102.declaration');
        Route::post('companies/{company}/form-102', [Form102Controller::class, 'store'])
            ->name('api.v1.companies.form-102.store');
        Route::post('companies/{company}/form-102/{declaration}/submit', [Form102Controller::class, 'submit'])
            ->name('api.v1.companies.form-102.submit');
        Route::post('companies/{company}/form-102/{declaration}/request-changes', [Form102Controller::class, 'requestChanges'])
            ->name('api.v1.companies.form-102.request-changes');
        Route::post('companies/{company}/form-102/{declaration}/approve', [Form102Controller::class, 'approve'])
            ->name('api.v1.companies.form-102.approve');
        Route::post('companies/{company}/form-102/{declaration}/file', [Form102Controller::class, 'file'])
            ->name('api.v1.companies.form-102.file');

        // Exportaciones PDF/Excel de declaraciones (F5-08 / US-27). La
        // generación corre en la cola `reports`; la descarga usa URL firmada
        // con expiración y exige el permiso de exportación.
        Route::post('companies/{company}/declarations/{declaration}/exports', [DeclarationExportController::class, 'store'])
            ->name('api.v1.companies.declarations.exports.store');
        Route::get('companies/{company}/declarations/{declaration}/exports/{export:public_id}', [DeclarationExportController::class, 'show'])
            ->name('api.v1.companies.declarations.exports.show');
        Route::get('exports/{export:public_id}/download', [DeclarationExportController::class, 'download'])
            ->middleware('signed')
            ->name('api.v1.exports.download');

        // Formulario 103 (F5-03).
        Route::get('companies/{company}/form-103', [Form103Controller::class, 'show'])
            ->name('api.v1.companies.form-103.show');
        Route::get('companies/{company}/form-103/declaration', [Form103Controller::class, 'declaration'])
            ->name('api.v1.companies.form-103.declaration');
        Route::post('companies/{company}/form-103', [Form103Controller::class, 'store'])
            ->name('api.v1.companies.form-103.store');
        Route::post('companies/{company}/form-103/{declaration}/submit', [Form103Controller::class, 'submit'])
            ->name('api.v1.companies.form-103.submit');
        Route::post('companies/{company}/form-103/{declaration}/request-changes', [Form103Controller::class, 'requestChanges'])
            ->name('api.v1.companies.form-103.request-changes');
        Route::post('companies/{company}/form-103/{declaration}/approve', [Form103Controller::class, 'approve'])
            ->name('api.v1.companies.form-103.approve');
        Route::post('companies/{company}/form-103/{declaration}/file', [Form103Controller::class, 'file'])
            ->name('api.v1.companies.form-103.file');

        // Credenciales del portal SRI (F1-06). El secreto nunca se devuelve y
        // cada lectura o cambio queda auditado en `sri_credential_accesses`.
        Route::get('companies/{company}/credential', [SriCredentialController::class, 'show'])
            ->name('api.v1.companies.credential.show');
        Route::put('companies/{company}/credential', [SriCredentialController::class, 'update'])
            ->name('api.v1.companies.credential.update');
        Route::post('companies/{company}/credential/rotate', [SriCredentialController::class, 'rotate'])
            ->name('api.v1.companies.credential.rotate');
        Route::delete('companies/{company}/credential', [SriCredentialController::class, 'destroy'])
            ->name('api.v1.companies.credential.destroy');

        // Carga manual de XML autorizado (F2-13 / US-14): contingencia cuando
        // el robot no entrega el paquete. Importación síncrona de un documento.
        Route::post('companies/{company}/fiscal_documents/manual', [ManualFiscalDocumentController::class, 'store'])
            ->name('api.v1.companies.fiscal_documents.manual.store');

        // Sincronización (F1-06 + F2-03 + F2-09a): usa las credenciales guardadas
        // y la clave de idempotencia del cliente para no duplicar runs. El
        // monitor consulta el listado y los archivos por polling.
        Route::get('sync-runs', [SyncRunController::class, 'index'])
            ->name('api.v1.sync-runs.index');
        Route::post('sync-runs', [SyncRunController::class, 'store'])
            ->name('api.v1.sync-runs.store');
        Route::get('sync-runs/{run}', [SyncRunController::class, 'show'])
            ->name('api.v1.sync-runs.show');
        Route::get('sync-runs/{run}/files', [SyncRunController::class, 'files'])
            ->name('api.v1.sync-runs.files');

        // Códigos CIIU del SRI (actividades económicas seleccionables).
        Route::get('economic-activity-codes', [EconomicActivityCodeController::class, 'index'])
            ->name('api.v1.economic-activity-codes.index');

        // Clasificación automática (F3-02 / US-16): reglas por tenant y
        // globales, dry-run antes de guardar y catálogo de categorías.
        Route::get('expense-categories', [ExpenseCategoryController::class, 'index'])
            ->name('api.v1.expense-categories.index');

        // Catálogos fiscales versionados (F3-09): solo lectura, con consulta de
        // la versión vigente en una fecha o del histórico completo.
        Route::get('catalogs/tax-rates', [FiscalCatalogController::class, 'taxRates'])
            ->name('api.v1.catalogs.tax-rates');
        Route::get('catalogs/retention-rates', [FiscalCatalogController::class, 'retentionRates'])
            ->name('api.v1.catalogs.retention-rates');

        // Tablas de porcentajes de retención gestionadas por la contadora (ADR-0010).
        Route::get('retention-tables', [RetentionRateTableController::class, 'index'])
            ->name('api.v1.retention-tables.index');
        Route::post('retention-tables', [RetentionRateTableController::class, 'store'])
            ->name('api.v1.retention-tables.store');
        Route::post('retention-tables/preview', [RetentionRateTableController::class, 'preview'])
            ->name('api.v1.retention-tables.preview');
        Route::post('retention-tables/copy', [RetentionRateTableController::class, 'copy'])
            ->name('api.v1.retention-tables.copy');
        Route::get('retention-tables/{retentionTable}', [RetentionRateTableController::class, 'show'])
            ->name('api.v1.retention-tables.show');
        Route::put('retention-tables/{retentionTable}/source', [RetentionRateTableController::class, 'updateSource'])
            ->name('api.v1.retention-tables.source');
        Route::post('retention-tables/{retentionTable}/activate', [RetentionRateTableController::class, 'activate'])
            ->name('api.v1.retention-tables.activate');
        Route::delete('retention-tables/{retentionTable}', [RetentionRateTableController::class, 'destroy'])
            ->name('api.v1.retention-tables.destroy');
        Route::get('catalogs/form-lines', [FiscalCatalogController::class, 'formLines'])
            ->name('api.v1.catalogs.form-lines');
        Route::get('catalogs/personal-expense-caps', [FiscalCatalogController::class, 'personalExpenseCaps'])
            ->name('api.v1.catalogs.personal-expense-caps');
        Route::post('classification-rules/dry-run', [ClassificationRuleController::class, 'dryRun'])
            ->name('api.v1.classification-rules.dry-run');
        Route::apiResource('classification-rules', ClassificationRuleController::class)
            ->parameters(['classification-rules' => 'rule'])
            ->names('api.v1.classification-rules');

        // Revisión humana de clasificaciones (F3-05 / US-18): cola priorizada
        // por estado, decisión individual y acciones masivas con resultado por
        // ítem. Aceptar confirma o corrige la categoría; rechazar devuelve el
        // ítem a `pending`.
        Route::get('classifications', [ClassificationController::class, 'index'])
            ->name('api.v1.classifications.index');
        Route::post('classifications/bulk-review', [ClassificationController::class, 'bulkReview'])
            ->name('api.v1.classifications.bulk-review');
        Route::patch('classifications/{classification}', [ClassificationController::class, 'review'])
            ->name('api.v1.classifications.review');

        // Hallazgos fiscales (F3-06): listado y actualización de estado.
        Route::get('fiscal-findings', [FiscalFindingController::class, 'index'])
            ->name('api.v1.fiscal-findings.index');
        Route::patch('fiscal-findings/{fiscal_finding}', [FiscalFindingController::class, 'update'])
            ->name('api.v1.fiscal-findings.update');
        Route::post('companies/{company}/fiscal-findings/detect', [FiscalFindingController::class, 'detect'])
            ->name('api.v1.companies.fiscal-findings.detect');

        // Aprobaciones contables versionadas; cada decisión queda en historial.
        Route::get('fiscal-signoffs', [FiscalSignoffController::class, 'index'])
            ->name('api.v1.fiscal-signoffs.index');
        Route::get('fiscal-signoffs/{stage}/source-files', [FiscalSignoffController::class, 'sourceFiles'])
            ->name('api.v1.fiscal-signoffs.source-files.index');
        Route::get('fiscal-signoffs/{stage}/source-files/{sourceFile}', [FiscalSignoffController::class, 'sourceFile'])
            ->name('api.v1.fiscal-signoffs.source-files.show');
        Route::post('fiscal-signoffs/{stage}/reviews', [FiscalSignoffController::class, 'store'])
            ->name('api.v1.fiscal-signoffs.reviews.store');

        // Historial de auditoría (F1-07), solo lectura y filtrado por tenant.
        Route::get('audit-logs', [AuditLogController::class, 'index'])
            ->name('api.v1.audit-logs.index');

        // Tiempo real (F1-08): autorización de canales privados y estado de la
        // conexión. El polling de F2-09a sigue siendo la fuente de verdad.
        Route::post('broadcasting/auth', BroadcastingAuthController::class)
            ->name('api.v1.broadcasting.auth');
        Route::get('realtime/status', RealtimeStatusController::class)
            ->name('api.v1.realtime.status');
    });
