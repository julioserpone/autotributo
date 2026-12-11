<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\RucType;

it('etiqueta cada tipo de RUC', function (): void {
    expect(RucType::Natural->label())->toBe('Persona natural')
        ->and(RucType::Public->label())->toBe('Sector público')
        ->and(RucType::Private->label())->toBe('Persona jurídica');
});
