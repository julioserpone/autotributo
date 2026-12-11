<?php

declare(strict_types=1);

use App\Domain\Classification\Data\ClassificationCategory;
use App\Domain\Classification\Data\ClassificationSuggestion;
use App\Domain\Classification\Enums\MatchType;
use App\Domain\Classification\Enums\ReviewDecision;

it('etiqueta cada decisión de revisión', function (): void {
    expect(ReviewDecision::Accept->label())->toBe('Aceptar')
        ->and(ReviewDecision::Reject->label())->toBe('Rechazar')
        ->and(ReviewDecision::Revert->label())->toBe('Revertir');
});

it('etiqueta cada tipo de coincidencia y distingue las que usan la descripción', function (MatchType $type, string $label, bool $usesDescription): void {
    expect($type->label())->toBe($label)
        ->and($type->usesDescription())->toBe($usesDescription);
})->with([
    [MatchType::Contains, 'La descripción contiene', true],
    [MatchType::StartsWith, 'La descripción empieza con', true],
    [MatchType::Exact, 'La descripción es exactamente', true],
    [MatchType::Regex, 'La descripción coincide con la expresión regular', true],
    [MatchType::ProviderRuc, 'El RUC del proveedor es', false],
    [MatchType::ItemCode, 'El código del ítem es', false],
]);

it('solo marca como regex al tipo regex', function (): void {
    expect(MatchType::Regex->isRegex())->toBeTrue()
        ->and(MatchType::Contains->isRegex())->toBeFalse();
});

it('acepta una categoría válida y rechaza identificadores o textos vacíos', function (): void {
    $category = new ClassificationCategory(id: 1, code: '2.3', name: 'Servicios profesionales');

    expect($category->code)->toBe('2.3');

    expect(fn (): ClassificationCategory => new ClassificationCategory(id: 0, code: '2.3', name: 'X'))
        ->toThrow(InvalidArgumentException::class, 'identificador');
    expect(fn (): ClassificationCategory => new ClassificationCategory(id: 1, code: '  ', name: 'X'))
        ->toThrow(InvalidArgumentException::class, 'código');
    expect(fn (): ClassificationCategory => new ClassificationCategory(id: 1, code: '2.3', name: ''))
        ->toThrow(InvalidArgumentException::class, 'nombre');
});

it('valida la sugerencia del clasificador', function (): void {
    $suggestion = new ClassificationSuggestion(categoryCode: '2.3', confidence: 0.9, reason: 'Coincide con servicios');

    expect($suggestion->confidence)->toBe(0.9);

    expect(fn (): ClassificationSuggestion => new ClassificationSuggestion('', 0.5, 'motivo'))
        ->toThrow(InvalidArgumentException::class, 'categoría');
    expect(fn (): ClassificationSuggestion => new ClassificationSuggestion('2.3', 1.5, 'motivo'))
        ->toThrow(InvalidArgumentException::class, 'confianza');
    expect(fn (): ClassificationSuggestion => new ClassificationSuggestion('2.3', NAN, 'motivo'))
        ->toThrow(InvalidArgumentException::class, 'confianza');
    expect(fn (): ClassificationSuggestion => new ClassificationSuggestion('2.3', 0.5, ' '))
        ->toThrow(InvalidArgumentException::class, 'motivo');
});
