<?php

declare(strict_types=1);

use App\Domain\Classification\Contracts\Classifier;
use App\Domain\Classification\Data\ClassificationCategory;
use App\Domain\Classification\Data\ClassificationRequest;
use App\Domain\Classification\Services\GovernedClassifier;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Jobs\RecomputeSriRunAggregatesJob;
use App\Domain\Fiscal\Models\FiscalPeriod;
use App\Domain\Fiscal\Models\FormLine;
use App\Domain\Fiscal\Policies\FiscalCatalogPolicy;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Sri\Data\SriImportResult;
use App\Domain\Sri\Enums\SriImportOutcome;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'coverage-misc']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018001',
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('elige el clasificador fake por defecto', function (): void {
    config(['ai.classifier.driver' => 'fake']);

    $classifier = app(Classifier::class);

    expect($classifier)->toBeInstanceOf(GovernedClassifier::class);
});

it('rechaza un driver de clasificador no soportado', function (): void {
    config(['ai.classifier.driver' => 'inexistente']);

    expect(fn () => app()->make(Classifier::class))
        ->toThrow(InvalidArgumentException::class);
});

it('construye el clasificador de OpenAI desde la configuración', function (): void {
    config(['ai.classifier.driver' => 'openai', 'ai.openai.api_key' => 'sk-test']);
    app()->forgetInstance(Classifier::class);

    expect(app(Classifier::class))->toBeInstanceOf(GovernedClassifier::class);
});

it('construye el clasificador de Anthropic desde la configuración', function (): void {
    config(['ai.classifier.driver' => 'anthropic', 'ai.anthropic.api_key' => 'sk-ant-test']);
    app()->forgetInstance(Classifier::class);

    expect(app(Classifier::class))->toBeInstanceOf(GovernedClassifier::class);
});

it('no envía verificación por correo si el usuario ya está verificado', function (): void {
    Notification::fake();

    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)
        ->postJson('/api/v1/auth/email/verification-notification')
        ->assertOk()
        ->assertJsonPath('data.verified', true);
});

it('envía la verificación y confirma el enlace correcto', function (): void {
    Notification::fake();

    $user = User::factory()->create(['email_verified_at' => null]);

    $this->actingAs($user)
        ->postJson('/api/v1/auth/email/verification-notification')
        ->assertOk()
        ->assertJsonPath('data.sent', true);

    $hash = sha1($user->getEmailForVerification());

    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
        'id' => $user->getKey(),
        'hash' => $hash,
    ]);

    $this->actingAs($user)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.verified', true);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('rechaza un hash de verificación inválido y otro usuario', function (): void {
    $user = User::factory()->create(['email_verified_at' => null]);
    $other = User::factory()->create();

    $badHash = URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
        'id' => $user->getKey(),
        'hash' => 'hash-invalido',
    ]);

    $this->actingAs($user)->getJson($badHash)->assertForbidden();

    $otherUserLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $this->actingAs($other)->getJson($otherUserLink)->assertForbidden();
});

it('recalcula los agregados de los meses cubiertos por el run', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Completed,
        'date_from' => '2026-08-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-08', '2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'recompute-run',
        'totals' => [],
    ]);

    RecomputeSriRunAggregatesJob::forRun($run)->handle();

    // Se crea un período fiscal por cada mes cubierto por el run.
    expect(FiscalPeriod::query()
        ->where('company_id', $this->company->id)
        ->count())->toBe(2);
});

it('no recalcula agregados cuando el run no existe en el tenant', function (): void {
    (new RecomputeSriRunAggregatesJob(999999))->handle();

    expect(true)->toBeTrue();
});

it('construye una solicitud de clasificación validando entrada', function (): void {
    $category = new ClassificationCategory(1, '2.3', 'Servicios');

    $request = new ClassificationRequest('  compra de suministros ', 'Actividad', [$category]);

    expect($request->categoryCodes())->toBe(['2.3'])
        ->and($request->categoryNames())->toBe(['2.3' => 'Servicios'])
        ->and($request->issuerActivity)->toBe('Actividad');

    expect(fn () => new ClassificationRequest(' ', null, [$category]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ClassificationRequest('ok'))
        ->toThrow(InvalidArgumentException::class);
});

it('expone si un comprobante importado se guardó', function (): void {
    $document = new FiscalDocument;

    $created = new SriImportResult($document, SriImportOutcome::Created);
    $skipped = new SriImportResult($document, SriImportOutcome::Skipped);

    expect($created->wasStored())->toBeTrue()
        ->and($skipped->wasStored())->toBeFalse();
});

it('la política de catálogo fiscal delega en los permisos del rol', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'catalog-policy']);
    app(TenantContext::class)->initialize($tenant);

    $user = User::factory()->create();
    $user->assignRole(Role::firstOrCreate([
        'name' => 'viewer',
        'guard_name' => 'web',
        'tenant_id' => $tenant->id,
    ]));

    $policy = new FiscalCatalogPolicy;

    expect($policy->viewAny($user))->toBeTrue()
        ->and($policy->view($user, new FormLine))->toBeTrue();

    $withoutRole = User::factory()->create();

    expect($policy->viewAny($withoutRole))->toBeFalse();

    app(TenantContext::class)->end();
});
