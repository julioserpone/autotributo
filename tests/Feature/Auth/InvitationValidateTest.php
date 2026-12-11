<?php

declare(strict_types=1);

use App\Domain\Tenancy\Models\Invitation;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'test']);
    $this->user = User::factory()->create();
});

function invitationValidateToken(Tenant $tenant, User $user, array $overrides = []): string
{
    $token = bin2hex(random_bytes(32));

    Invitation::create([
        'tenant_id' => $tenant->id,
        'invited_by' => $user->id,
        'email' => 'validate@autotributo.test',
        'role' => 'assistant',
        'token_hash' => hash('sha256', $token),
        'expires_at' => now()->addDays(7),
        ...$overrides,
    ]);

    return $token;
}

it('rechaza la validación sin token', function (): void {
    $this->getJson('/api/v1/auth/invitations/validate')
        ->assertStatus(422)
        ->assertJsonPath('message', 'La invitación no es válida o ha expirado.');
});

it('rechaza un token desconocido', function (): void {
    $this->getJson('/api/v1/auth/invitations/validate?token=desconocido')
        ->assertStatus(422)
        ->assertJsonPath('message', 'La invitación no es válida, fue anulada o ha expirado.');
});

it('rechaza una invitación expirada o ya aceptada', function (): void {
    $expired = invitationValidateToken($this->tenant, $this->user, ['expires_at' => now()->subDay()]);
    $accepted = invitationValidateToken($this->tenant, $this->user, ['accepted_at' => now()]);

    foreach ([$expired, $accepted] as $token) {
        $this->getJson('/api/v1/auth/invitations/validate?token='.$token)
            ->assertStatus(422);
    }
});

it('valida una invitación vigente', function (): void {
    $token = invitationValidateToken($this->tenant, $this->user);

    $this->getJson('/api/v1/auth/invitations/validate?token='.$token)
        ->assertOk()
        ->assertJsonPath('data.valid', true);
});
