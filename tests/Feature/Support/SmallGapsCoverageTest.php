<?php

declare(strict_types=1);

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Companies\Models\Company;
use App\Domain\Companies\Policies\CompanyPolicy;
use App\Domain\Fiscal\Actions\ReconcileDeclaration;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Sri\Actions\ImportManualSriFiscalDocument;
use App\Domain\Sri\Actions\ReconcileSriRun;
use App\Domain\Sri\Actions\ReconcileSriRuns;
use App\Domain\Sri\Actions\RecoverSriRunFromS3;
use App\Domain\Sri\Actions\ResolveStaleSriRun;
use App\Domain\Sri\Enums\SriSyncRunFileStatus;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Exceptions\SriXmlException;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Sri\Models\SriSyncRunFile;
use App\Domain\Tenancy\Actions\InviteUser;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Exceptions\UserAlreadyInTenant;
use App\Domain\Tenancy\Http\Middleware\EnsureTwoFactorSetupComplete;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Requests\Fiscal\PersistForm104DeclarationRequest;
use App\Http\Resources\SriSyncRunFileResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'small-gaps']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018001',
    ]);

    $makeUser = function (MembershipRole $role): User {
        app(TenantContext::class)->initialize($this->tenant);

        $user = User::factory()->create();

        $user->assignRole(Role::firstOrCreate([
            'name' => $role->value,
            'guard_name' => 'web',
            'tenant_id' => $this->tenant->id,
        ]));

        return $user;
    };

    $this->owner = $makeUser(MembershipRole::Owner);
    $this->assistant = $makeUser(MembershipRole::Assistant);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('registra auditoría sin tenant activo y devuelve null en el id', function (): void {
    app(TenantContext::class)->end();

    $log = app(RecordAudit::class)->handle('login', $this->company);

    expect($log->tenant_id)->toBeNull();
});

it('expone el tenant del contexto en el modelo de usuario', function (): void {
    expect($this->owner->getPermissionsTeamId())->toBe($this->tenant->id);

    app(TenantContext::class)->end();

    expect($this->owner->getPermissionsTeamId())->toBeNull();
});

it('indica si una empresa está activa', function (): void {
    expect($this->company->isActive())->toBeTrue();

    $inactive = new Company(['status' => Company::STATUS_ARCHIVED]);

    expect($inactive->isActive())->toBeFalse();
});

it('restaura una empresa solo con permiso de archivo y del mismo tenant', function (): void {
    $policy = new CompanyPolicy;

    expect($policy->restore($this->owner, $this->company))->toBeTrue()
        ->and($policy->restore($this->assistant, $this->company))->toBeFalse();
});

it('permite las rutas de configuración de 2FA mientras el setup está pendiente', function (): void {
    $middleware = new EnsureTwoFactorSetupComplete;

    $allowed = Request::create('/api/v1/auth/me');
    $allowed->setLaravelSession(app('session')->driver());
    $allowed->session()->put('auth.two_factor.setup_required', true);

    $response = $middleware->handle($allowed, fn () => response('ok'));

    expect($response->getContent())->toBe('ok');

    $blocked = Request::create('/api/v1/companies');
    $blocked->setLaravelSession(app('session')->driver());
    $blocked->session()->put('auth.two_factor.setup_required', true);

    expect(fn () => $middleware->handle($blocked, fn () => response('ok')))
        ->toThrow(HttpException::class);
});

it('filtra el historial de auditoría por rango de fechas', function (): void {
    AuditLog::query()->create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'event' => 'updated',
        'auditable_type' => Company::class,
        'auditable_id' => $this->company->id,
        'old_values' => [],
        'new_values' => [],
        'ip_address' => '127.0.0.1',
        'user_agent' => 'pest',
        'url' => 'http://localhost',
    ]);

    $today = now()->toDateString();

    $this->actingAs($this->owner)
        ->getJson('/api/v1/audit-logs?date_from='.$today.'&date_to='.$today)
        ->assertOk()
        ->assertJsonPath('data.0.event', 'updated');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/audit-logs?date_from='.now()->addDay()->toDateString())
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('responde 422 al solicitar el enlace de contraseña para un correo inexistente', function (): void {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nadie@autotributo.test'])
        ->assertStatus(422)
        ->assertJsonStructure(['message']);
});

it('rechaza el envío de verificación sin usuario autenticado', function (): void {
    expect(fn () => (new EmailVerificationController)->send(Request::create('/api/v1/auth/email/verification-notification')))
        ->toThrow(HttpException::class);
});

it('confirma la verificación de un correo ya verificado', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(5), [
        'id' => $user->getKey(),
        'hash' => sha1($user->getEmailForVerification()),
    ]);

    $this->actingAs($user)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.verified', true);
});

it('rechaza invitar a un usuario que ya pertenece al tenant', function (): void {
    $invited = User::factory()->create(['email' => 'miembro@autotributo.test']);

    Membership::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $invited->id,
        'role' => MembershipRole::Assistant->value,
    ]);

    expect(fn () => app(InviteUser::class)->handle(
        $this->tenant,
        $this->owner,
        'miembro@autotributo.test',
        MembershipRole::Assistant->value,
    ))->toThrow(UserAlreadyInTenant::class);
});

it('rechaza reconciliar una declaración sin empresa', function (): void {
    $declaration = new TaxDeclaration([
        'company_id' => 999999,
        'year' => 2026,
        'month' => 9,
        'payload' => [],
    ]);

    expect(fn () => app(ReconcileDeclaration::class)->handle($declaration))
        ->toThrow(RuntimeException::class);
});

it('ignora un payload de declaración sin líneas y detecta diferencias', function (): void {
    $declaration = TaxDeclaration::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'form_code' => '104',
        'year' => 2026,
        'month' => 9,
        'version' => 1,
        'status' => 'draft',
        'payload' => ['lines' => 'no-es-un-array'],
    ]);

    $action = app(ReconcileDeclaration::class);

    // Sin líneas declaradas, todas las líneas calculadas son diferencias.
    expect($action->hasDifferences($declaration))->toBeTrue();
});

it('valida los límites de la reconciliación periódica de runs', function (): void {
    $reflection = new ReflectionClass(ReconcileSriRuns::class);
    $action = $reflection->newInstanceWithoutConstructor();

    expect(fn () => $action->handle(0))->toThrow(InvalidArgumentException::class);

    $dependency = fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();

    expect(fn () => new ReconcileSriRuns(
        $dependency(ReconcileSriRun::class),
        $dependency(RecoverSriRunFromS3::class),
        $dependency(ResolveStaleSriRun::class),
        0,
    ))->toThrow(InvalidArgumentException::class);
});

it('rechaza XML vacío y demasiado grande en la importación manual', function (): void {
    $action = app(ImportManualSriFiscalDocument::class);

    expect(fn () => $action->handle($this->company, '   '))
        ->toThrow(SriXmlException::class);

    expect(fn () => $action->handle($this->company, str_repeat('A', 2_100_000)))
        ->toThrow(SriXmlException::class);
});

it('resuelve el tipo de archivo y el número de documento en el recurso', function (): void {
    $key = str_repeat('1', 49);

    $file = new SriSyncRunFile([
        'id' => 1,
        'file_name' => 'manifest.json',
        'status' => SriSyncRunFileStatus::Pending,
        'document_type' => null,
    ]);

    $manifest = (new SriSyncRunFileResource($file))->toArray(Request::create('/'));

    expect($manifest['file_kind'])->toBe('Manifiesto')
        ->and($manifest['file_name'])->toBe('manifest.json')
        ->and($manifest['document_number'])->toBeNull();

    $keys = new SriSyncRunFile([
        'id' => 2,
        'file_name' => 'abc-claves.json',
        'status' => SriSyncRunFileStatus::Pending,
    ]);

    expect((new SriSyncRunFileResource($keys))->toArray(Request::create('/'))['file_kind'])
        ->toBe('Índice de claves');

    $import = new SriSyncRunFile([
        'id' => 3,
        'file_name' => $key.'.json',
        'status' => SriSyncRunFileStatus::Pending,
    ]);

    $imported = (new SriSyncRunFileResource($import))->toArray(Request::create('/'));

    expect($imported['file_name'])->toBe('111-111-111111111')
        ->and($imported['file_kind'])->toBe('Resultado de importación');

    foreach (['a.pdf' => 'RIDE (PDF)', 'a.txt' => 'Resumen TXT', 'a.xml' => 'XML', 'a.doc' => 'Archivo'] as $name => $kind) {
        $model = new SriSyncRunFile([
            'id' => 4,
            'file_name' => $name,
            'status' => SriSyncRunFileStatus::Pending,
        ]);

        expect((new SriSyncRunFileResource($model))->toArray(Request::create('/'))['file_kind'])->toBe($kind);
    }
});

it('progresa entre 0 y 100 según el estado y los totales del run', function (): void {
    $makeRun = function (SriSyncRunStatus $status, array $totals): SriSyncRun {
        return new SriSyncRun([
            'status' => $status,
            'totals' => $totals,
        ]);
    };

    expect($makeRun(SriSyncRunStatus::Parsing, ['found' => 0])->progressPercentage())->toBeNull();

    expect($makeRun(SriSyncRunStatus::Parsing, [
        'found' => 10,
        'imported' => 5,
        'updated' => 0,
        'skipped' => 0,
        'failed' => 0,
    ])->progressPercentage())->toBe(50.0);

    expect($makeRun(SriSyncRunStatus::Completed, [
        'found' => 10,
        'imported' => 5,
        'updated' => 2,
        'skipped' => 3,
        'failed' => 0,
    ])->progressPercentage())->toBe(100.0);
});

it('rechaza transiciones inválidas y marca fallo solo en runs activos', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Completed,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'small-gaps-completed',
        'totals' => [],
    ]);

    expect(fn () => $run->transitionTo(SriSyncRunStatus::Invoking))
        ->toThrow(InvalidArgumentException::class);

    $run->markFailed('x', 'y');

    expect($run->status)->toBe(SriSyncRunStatus::Completed);
});

it('devuelve 404 cuando la ruta no expone una empresa en el request del 104', function (): void {
    $request = PersistForm104DeclarationRequest::create('/x', 'POST');
    $route = new Route(['GET'], '/x', fn () => null);
    $route->bind($request);
    $request->setRouteResolver(fn () => $route);

    expect(fn () => $request->authorize())->toThrow(HttpException::class);
});
