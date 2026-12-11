<?php

declare(strict_types=1);

use App\Domain\Companies\Exceptions\SriCredentialDecryptionFailed;
use App\Domain\Companies\Exceptions\SriCredentialUnavailable;

it('describe el fallo de descifrado sin exponer el blob', function (): void {
    $exception = SriCredentialDecryptionFailed::forCompany(7, 2, 'auth tag inválido');

    expect($exception->getMessage())
        ->toContain('empresa 7')
        ->toContain('clave v2')
        ->toContain('auth tag inválido');
});

it('describe una credencial no descifrable', function (): void {
    expect(SriCredentialUnavailable::notDecryptable('ABC')->getMessage())
        ->toContain('ABC')
        ->toContain('no se puede descifrar');
});

it('describe una credencial con estado inválido', function (): void {
    expect(SriCredentialUnavailable::invalidStatus('ABC', 'locked')->getMessage())
        ->toContain('locked')
        ->toContain('actualícela');
});
