<?php

declare(strict_types=1);

use App\Domain\Companies\Actions\Credentials\MarkCredentialStatus;
use App\Domain\Companies\Actions\Credentials\SriCredentialState;
use App\Domain\Companies\Data\SriCredentialSnapshot;
use App\Domain\Companies\Models\Company;
use App\Domain\Companies\Models\SriCredential;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'credential-state']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create(['tenant_id' => $this->tenant->id]);
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

function credentialFor(Company $company, array $overrides = []): SriCredential
{
    return SriCredential::query()->forceCreate(array_merge([
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'username' => '0990000018001',
        'password_ciphertext' => 'blob',
        'status' => SriCredential::STATUS_ACTIVE,
        'failure_count' => 0,
    ], $overrides));
}

it('marca un éxito reiniciando los fallos y actualizando last_success_at', function (): void {
    $credential = credentialFor($this->company, ['status' => SriCredential::STATUS_INVALID, 'failure_count' => 2]);

    app(MarkCredentialStatus::class)->success($credential);

    $fresh = $credential->fresh();

    expect($fresh->status)->toBe(SriCredential::STATUS_ACTIVE)
        ->and($fresh->failure_count)->toBe(0)
        ->and($fresh->last_success_at)->not->toBeNull();
});

it('invalida la credencial tras alcanzar el umbral de fallos', function (): void {
    $credential = credentialFor($this->company);
    $action = app(MarkCredentialStatus::class);

    $action->failure($credential);
    expect($credential->fresh()->failure_count)->toBe(1)
        ->and($credential->fresh()->status)->toBe(SriCredential::STATUS_ACTIVE);

    $action->failure($credential->fresh());
    $action->failure($credential->fresh());

    $fresh = $credential->fresh();

    expect($fresh->failure_count)->toBe(3)
        ->and($fresh->status)->toBe(SriCredential::STATUS_INVALID)
        ->and($fresh->last_failure_at)->not->toBeNull();
});

it('respeta el umbral configurado al marcar fallos', function (): void {
    $credential = credentialFor($this->company);
    $action = new MarkCredentialStatus(failureThreshold: 1);

    $action->failure($credential);

    expect($credential->fresh()->status)->toBe(SriCredential::STATUS_INVALID);
});

it('expone el estado sin secreto cuando la credencial existe', function (): void {
    $credential = credentialFor($this->company);

    $snapshot = app(SriCredentialState::class)->handle($this->company);

    expect($snapshot)->toBeInstanceOf(SriCredentialSnapshot::class)
        ->and($snapshot->exists)->toBeTrue()
        ->and($snapshot->publicId)->toBe($credential->public_id)
        ->and($snapshot->username)->toBe('0990000018001')
        ->and($snapshot->status)->toBe(SriCredential::STATUS_ACTIVE)
        ->and($snapshot->failureCount)->toBe(0);
});

it('reporta una creencia ausente cuando la empresa no tiene credencial', function (): void {
    $snapshot = app(SriCredentialState::class)->handle($this->company);

    expect($snapshot->exists)->toBeFalse()
        ->and($snapshot->publicId)->toBeNull()
        ->and($snapshot->username)->toBeNull();
});

it('serializa las marcas de tiempo del snapshot en ISO 8601', function (): void {
    $credential = credentialFor($this->company);
    $credential->forceFill([
        'last_used_at' => now(),
        'last_success_at' => now(),
        'last_failure_at' => now(),
        'rotated_at' => now(),
    ])->save();

    $snapshot = SriCredentialSnapshot::fromModel($credential->fresh());

    expect($snapshot->lastUsedAt)->toContain('T')
        ->and($snapshot->lastSuccessAt)->toContain('T')
        ->and($snapshot->lastFailureAt)->toContain('T')
        ->and($snapshot->rotatedAt)->toContain('T');
});
