<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Audit\Policies\AuditLogPolicy;
use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ClassificationRule;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Classification\Policies\ClassificationPolicy;
use App\Domain\Classification\Policies\ClassificationRulePolicy;
use App\Domain\Classification\Policies\ExpenseCategoryPolicy;
use App\Domain\Companies\Models\Company;
use App\Domain\Companies\Policies\CompanyPolicy;
use App\Domain\Companies\Policies\SriCredentialPolicy;
use App\Domain\Fiscal\Models\FiscalFinding;
use App\Domain\Fiscal\Models\FiscalSignoffReview;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Models\PersonalExpenseCap;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Models\TaxRate;
use App\Domain\Fiscal\Policies\FiscalCatalogPolicy;
use App\Domain\Fiscal\Policies\FiscalFindingPolicy;
use App\Domain\Fiscal\Policies\FiscalSignoffPolicy;
use App\Domain\Fiscal\Policies\RetentionRateTablePolicy;
use App\Domain\Fiscal\Policies\TaxDeclarationPolicy;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\IvaNatureRule;
use App\Domain\FiscalDocuments\Policies\FiscalDocumentPolicy;
use App\Domain\FiscalDocuments\Policies\IvaNatureRulePolicy;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Policies\SriSyncRunPolicy;
use App\Domain\Tenancy\Exceptions\InvalidTenancyMode;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Policies\MembershipPolicy;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $mode = (string) config('tenancy.mode');

        if (! in_array($mode, ['single', 'multi'], true)) {
            throw InvalidTenancyMode::forMode($mode);
        }

        // Falla ruidosamente en desarrollo y tests ante consultas N+1,
        // atributos inexistentes o asignaciones masivas no permitidas.
        Model::shouldBeStrict(! $this->app->isProduction());

        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(SriSyncRun::class, SriSyncRunPolicy::class);
        Gate::policy(FiscalDocument::class, FiscalDocumentPolicy::class);
        Gate::policy(IvaNatureRule::class, IvaNatureRulePolicy::class);
        Gate::policy(FiscalFinding::class, FiscalFindingPolicy::class);
        Gate::policy(FiscalSignoffReview::class, FiscalSignoffPolicy::class);
        Gate::policy(TaxDeclaration::class, TaxDeclarationPolicy::class);
        Gate::policy(Membership::class, MembershipPolicy::class);
        Gate::policy(ClassificationRule::class, ClassificationRulePolicy::class);
        Gate::policy(ExpenseCategory::class, ExpenseCategoryPolicy::class);
        Gate::policy(Classification::class, ClassificationPolicy::class);
        Gate::policy(TaxRate::class, FiscalCatalogPolicy::class);
        Gate::policy(RetentionRate::class, FiscalCatalogPolicy::class);
        Gate::policy(RetentionRateTable::class, RetentionRateTablePolicy::class);
        Gate::policy(FormLine::class, FiscalCatalogPolicy::class);
        Gate::policy(PersonalExpenseCap::class, FiscalCatalogPolicy::class);

        // Las credenciales se autorizan sobre la empresa, porque todavía pueden
        // no existir cuando el contador las crea por primera vez.
        Gate::define('credentials.view', [SriCredentialPolicy::class, 'view']);
        Gate::define('credentials.update', [SriCredentialPolicy::class, 'update']);
        Gate::define('credentials.delete', [SriCredentialPolicy::class, 'delete']);
    }
}
