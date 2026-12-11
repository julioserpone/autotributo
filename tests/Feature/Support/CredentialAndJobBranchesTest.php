<?php

declare(strict_types=1);

use App\Domain\Companies\Actions\Credentials\ReadSriCredential;
use App\Domain\Companies\Exceptions\SriCredentialsMissing;
use App\Domain\Companies\Exceptions\SriCredentialUnavailable;
use App\Domain\Companies\Models\Company;
use App\Domain\Companies\Models\SriCredential;
use App\Domain\Companies\Models\SriCredentialAccess;
use App\Domain\Sri\Enums\SriSyncRunStatus;
use App\Domain\Sri\Jobs\FinalizeSriRunJob;
use App\Domain\Sri\Jobs\ImportSriChunkJob;
use App\Domain\Sri\Jobs\ProcessSriRunJob;
use App\Domain\Sri\Models\SriSyncRun;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\Crypto\SriCredentialCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'coverage-credentials']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create([
        'tenant_id' => $this->tenant->id,
        'ruc' => '0990000018001',
        'legal_name' => 'ACME S.A.',
    ]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

it('exige una credencial existente para leerla', function (): void {
    expect(fn () => app(ReadSriCredential::class)->handle($this->company))
        ->toThrow(SriCredentialsMissing::class);
});

it('no entrega el secreto de una credencial con estado inválido', function (): void {
    SriCredential::query()->forceCreate([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'username' => '0990000018001',
        'password_ciphertext' => 'blob',
        'status' => SriCredential::STATUS_INVALID,
        'failure_count' => 3,
    ]);

    expect(fn () => app(ReadSriCredential::class)->handle($this->company))
        ->toThrow(SriCredentialUnavailable::class);

    expect(SriCredentialAccess::query()->count())->toBe(0);
});

it('audita el acceso y actualiza last_used_at al leer una credencial activa', function (): void {
    $cipher = app(SriCredentialCipher::class);

    SriCredential::query()->forceCreate([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'username' => '0990000018001',
        'password_ciphertext' => $cipher->encrypt('secreto'),
        'status' => SriCredential::STATUS_ACTIVE,
        'failure_count' => 0,
    ]);

    $user = User::factory()->create();
    $credentials = app(ReadSriCredential::class)->handle($this->company, userId: $user->id, ip: '127.0.0.1');

    expect($credentials->ruc)->toBe('0990000018001')
        ->and($credentials->toSealingPayload()['password'])->toBe('secreto')
        ->and(SriCredentialAccess::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(SriCredential::query()->firstOrFail()->last_used_at)->not->toBeNull();
});

it('reporta una credencial no descifrable y audita el intento', function (): void {
    SriCredential::query()->forceCreate([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'username' => '0990000018001',
        'password_ciphertext' => 'blob-corrupto',
        'status' => SriCredential::STATUS_ACTIVE,
        'failure_count' => 0,
    ]);

    expect(fn () => app(ReadSriCredential::class)->handle($this->company))
        ->toThrow(SriCredentialUnavailable::class);

    // El acceso se registra antes de descifrar: la auditoría no depende de ello.
    expect(SriCredentialAccess::query()->count())->toBe(1);
});

it('un lote de importación sin run en el tenant no hace nada', function (): void {
    (new ImportSriChunkJob(999999, '01', '2026-09', [str_repeat('1', 49)]))->handle();

    expect(true)->toBeTrue();
});

it('un lote de importación con un run en estado final no se procesa', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Completed,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'chunk-final',
        'totals' => [],
    ]);

    (new ImportSriChunkJob($run->id, '01', '2026-09', [str_repeat('1', 49)]))->handle();

    expect($run->fresh()->status)->toBe(SriSyncRunStatus::Completed);
});

it('un lote de importación con tipo inválido no se procesa', function (): void {
    $run = SriSyncRun::query()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
        'status' => SriSyncRunStatus::Parsing,
        'date_from' => '2026-09-01',
        'date_to' => '2026-09-30',
        'periods' => ['2026-09'],
        'document_types' => ['01'],
        'idempotency_key' => 'chunk-invalid-type',
        'totals' => [],
    ]);

    (new ImportSriChunkJob($run->id, '99', '2026-09', []))->handle();

    expect($run->fresh()->status)->toBe(SriSyncRunStatus::Parsing);
});

it('el cierre de un run inexistente libera el bloqueo', function (): void {
    $lock = Cache::lock(ProcessSriRunJob::lockKeyFor(999999), 3600);

    expect($lock->get())->toBeTrue();

    (new FinalizeSriRunJob(999999))->handle();

    // El job liberó el bloqueo: se puede volver a tomar.
    $again = Cache::lock(ProcessSriRunJob::lockKeyFor(999999), 3600);
    expect($again->get())->toBeTrue();
    $again->release();
});
