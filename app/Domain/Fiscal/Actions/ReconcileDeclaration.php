<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Actions;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use Illuminate\Support\Collection;

/**
 * Reconcilia una declaración persistida contra el cálculo actual del período.
 *
 * Devuelve la lista de casilleros cuyo valor declarado difiere del valor que
 * produciría `BuildForm104Draft` hoy. Una diferencia no justificada bloquea la
 * aprobación de la declaración (F5-06).
 */
final readonly class ReconcileDeclaration
{
    public function __construct(private BuildForm104Draft $build) {}

    /**
     * @return list<array{line_code: string, label: string, declared_cents: int|null, computed_cents: int|null, delta_cents: int}>
     */
    public function handle(TaxDeclaration $declaration): array
    {
        $company = $declaration->company;

        if (! $company instanceof Company) {
            throw new \RuntimeException('La declaración no tiene empresa asociada.');
        }

        $draft = $this->build->handle($company, (int) $declaration->year, (int) $declaration->month, $declaration->period_kind);

        $declaredLines = is_array($declaration->payload['lines'] ?? null)
            ? $declaration->payload['lines']
            : [];
        $computedLines = is_array($draft->toArray()['lines'] ?? null)
            ? $draft->toArray()['lines']
            : [];

        /** @var Collection<string, array<string, mixed>> $declared */
        $declared = collect($declaredLines)->keyBy('field');
        /** @var Collection<string, array<string, mixed>> $computed */
        $computed = collect($computedLines)->keyBy('field');

        $differences = [];

        foreach ($computed as $field => $computedLine) {
            $declaredLine = $declared->get($field);

            $declaredValue = is_array($declaredLine) ? ($declaredLine['value_cents'] ?? null) : null;
            $computedValue = is_array($computedLine) ? ($computedLine['value_cents'] ?? null) : null;

            if ($declaredValue === $computedValue) {
                continue;
            }

            $differences[] = [
                'line_code' => (string) $field,
                'label' => is_array($computedLine) ? (string) ($computedLine['label'] ?? $field) : (string) $field,
                'declared_cents' => is_int($declaredValue) ? $declaredValue : null,
                'computed_cents' => is_int($computedValue) ? $computedValue : null,
                'delta_cents' => (int) ($computedValue ?? 0) - (int) ($declaredValue ?? 0),
            ];
        }

        return $differences;
    }

    public function hasDifferences(TaxDeclaration $declaration): bool
    {
        return $this->handle($declaration) !== [];
    }
}
