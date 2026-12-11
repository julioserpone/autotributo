<?php

declare(strict_types=1);
use App\Domain\Audit\Listeners\RecordAuthenticationEvent;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Classification\Data\ClassificationReviewData;
use App\Domain\Classification\Enums\ReviewDecision;
use App\Domain\Companies\Models\Company;
use App\Domain\Companies\Models\SriCredential;
use App\Domain\Fiscal\Actions\ResolveRetentionRate;
use App\Domain\Fiscal\Enums\FiscalRiskStatus;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\FiscalFinding;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Domain\Sri\Data\SriAccessKey;
use App\Domain\Sri\Data\SriRobotObjectPath;
use App\Domain\Sri\Data\SriTextReportParseResult;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Enums\SriIssuedStatus;
use App\Domain\Sri\Enums\SriSyncFlow;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Sri\AccessKeyFactory;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('etiqueta y distingue los estados de una tabla de retenciones', function (): void {
    expect(RetentionTableStatus::Draft->label())->toBe('Borrador')
        ->and(RetentionTableStatus::Active->label())->toBe('Activa')
        ->and(RetentionTableStatus::Superseded->label())->toBe('Reemplazada')
        ->and(RetentionTableStatus::Draft->isEditable())->toBeTrue()
        ->and(RetentionTableStatus::Active->isEditable())->toBeFalse()
        ->and(RetentionTableStatus::Superseded->isEditable())->toBeFalse();
});

it('construye las rutas de objetos del robot para recibidos y emitidos', function (): void {
    $path = new SriRobotObjectPath('DEV', ' 1758871873001 ', ' 2026-09 ');

    expect($path->environment)->toBe('dev')
        ->and($path->directory())->toBe('dev/1758871873001/2026-09')
        ->and($path->prefix())->toBe('dev/1758871873001/2026-09/')
        ->and($path->manifest())->toBe('dev/1758871873001/2026-09/manifest.json')
        ->and($path->textReport(SriDocumentType::FiscalDocument))
        ->toBe('dev/1758871873001/2026-09/facturas-recibidas-2026-09.txt');

    $issued = $path->textReport(
        SriDocumentType::FiscalDocument,
        SriSyncFlow::Issued,
        SriIssuedStatus::Authorized,
    );

    expect($issued)->toContain('emitidas');
});

it('exige estado para construir rutas de emitidos', function (): void {
    $path = new SriRobotObjectPath('dev', '1758871873001', '2026-09');

    expect(fn () => $path->textReport(
        SriDocumentType::FiscalDocument,
        SriSyncFlow::Issued,
    ))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $path->accessKeys(
            SriDocumentType::FiscalDocument,
            SriSyncFlow::Issued,
        ))->toThrow(InvalidArgumentException::class);
});

it('rechaza ambiente, RUC, período y clave de acceso inválidos en rutas', function (): void {
    expect(fn () => new SriRobotObjectPath('bad env', '1758871873001', '2026-09'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SriRobotObjectPath('dev', '123', '2026-09'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new SriRobotObjectPath('dev', '1758871873001', '2026/09'))
        ->toThrow(InvalidArgumentException::class);

    $path = new SriRobotObjectPath('dev', '1758871873001', '2026-09');

    expect(fn () => $path->xml(SriDocumentType::FiscalDocument, '123'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $path->ride(SriDocumentType::FiscalDocument, SriIssuedStatus::Authorized, '123'))
        ->toThrow(InvalidArgumentException::class);
});

it('resume el resultado del TXT de claves', function (): void {
    $key = new SriAccessKey(AccessKeyFactory::make(sequential: '000000001'));

    $result = new SriTextReportParseResult(
        period: '2026-09',
        accessKeys: [$key],
        invalidLines: [['line' => 2, 'value' => 'x', 'reason' => 'inválida']],
        totalLines: 2,
    );

    expect($result->values())->toBe([$key->value])
        ->and($result->count())->toBe(1)
        ->and($result->isEmpty())->toBeFalse()
        ->and($result->hasInvalidLines())->toBeTrue();

    $empty = new SriTextReportParseResult('2026-09', []);

    expect($empty->isEmpty())->toBeTrue()
        ->and($empty->hasInvalidLines())->toBeFalse();
});

it('oculta el blob de la credencial en serialización y depuración', function (): void {
    $credential = new SriCredential([
        'username' => '0990000018001',
        'password_ciphertext' => 'blob-secreto',
        'status' => SriCredential::STATUS_ACTIVE,
    ]);

    expect($credential->toArray())->not->toHaveKey('password_ciphertext')
        ->and($credential->isActive())->toBeTrue()
        ->and($credential->__debugInfo()['password_ciphertext'])->toBe('***')
        ->and(json_encode($credential))->not->toContain('blob-secreto');
});
it('normaliza la decisión de revisión desde un array', function (): void {
    $accept = ClassificationReviewData::fromArray([
        'decision' => 'accept',
        'expense_category_id' => '7',
    ]);

    expect($accept->isAccept())->toBeTrue()
        ->and($accept->expenseCategoryId)->toBe(7);

    $reject = ClassificationReviewData::fromArray(['decision' => ReviewDecision::Reject]);
    $revert = new ClassificationReviewData(ReviewDecision::Revert);

    expect($reject->isReject())->toBeTrue()
        ->and($reject->expenseCategoryId)->toBeNull()
        ->and($revert->isRevert())->toBeTrue();
});

it('filtra hallazgos abiertos por empresa', function (): void {
    $tenant = Tenant::factory()->create();
    app(TenantContext::class)->initialize($tenant);

    $company = Company::factory()->create(['tenant_id' => $tenant->id]);

    FiscalFinding::factory()->create([
        'tenant_id' => $tenant->id,
        'company_id' => $company->id,
        'status' => FiscalRiskStatus::Open,
    ]);

    $open = FiscalFinding::query()
        ->open()
        ->forCompany($company->id)
        ->count();

    expect($open)->toBe(1);

    app(TenantContext::class)->end();
});

it('resuelve la tarifa de retención vigente a la fecha del documento', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'resolve-rate-'.Str::lower(Str::random(6))]);
    app(TenantContext::class)->initialize($tenant);

    $table = RetentionRateTable::query()->firstOrCreate(
        ['tax_type' => 'IR', 'effective_from' => '2026-03-01'],
        [
            'name' => 'Marzo 2026',
            'status' => 'active',
            'revision' => 1,
            'row_count' => 1,
        ],
    );

    foreach ($table->rates()->get() as $existing) {
        $existing->delete();
    }

    RetentionRate::query()->create([
        'retention_rate_table_id' => $table->id,
        'tax_type' => 'IR',
        'code' => '303',
        'label' => 'Servicios',
        'rate' => '10',
        'rate_kind' => 'fixed',
        'valid_from' => '2026-03-01',
        'source' => 'import',
    ]);

    $action = app(ResolveRetentionRate::class);

    $rate = $action->forDocument(CarbonImmutable::parse('2026-03-15'), RetentionTaxType::IncomeTax, '303');
    $missing = $action->forDocument(CarbonImmutable::parse('2026-03-15'), RetentionTaxType::IncomeTax, '999');
    $outside = $action->forDocument(CarbonImmutable::parse('2026-02-15'), RetentionTaxType::IncomeTax, '303');

    expect($rate?->code)->toBe('303')
        ->and($missing)->toBeNull()
        ->and($outside)->toBeNull()
        ->and($action->tablesForDate(CarbonImmutable::parse('2026-03-15')))->toHaveCount(1)
        ->and($action->tablesForDate(CarbonImmutable::parse('2026-03-15'), RetentionTaxType::Vat))->toHaveCount(0);

    app(TenantContext::class)->end();
});

it('audita login, logout y login fallido sin usuarios no locales', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'audit-login-'.Str::lower(Str::random(6))]);
    app(TenantContext::class)->initialize($tenant);

    $user = User::factory()->create();
    $listener = app(RecordAuthenticationEvent::class);

    $listener->handleLogin(new Login('web', $user, true));
    $listener->handleLogout(new Logout('web', $user));
    $listener->handleFailed(new Failed('web', $user, ['email' => 'x@example.com']));

    $events = AuditLog::query()->pluck('event')->all();

    expect($events)->toContain('login')
        ->and($events)->toContain('logout')
        ->and($events)->toContain('login_failed');

    // Un usuario que no es el modelo local se ignora.
    $listener->handleLogin(new Login('web', new stdClass, false));
    $listener->handleLogout(new Logout('web', null));

    app(TenantContext::class)->end();
});
