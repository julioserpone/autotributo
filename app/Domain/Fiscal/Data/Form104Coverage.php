<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Data;

/**
 * Diagnóstico agregado de cobertura del Formulario 104 (F5-09h).
 *
 * Es un reporte derivado y de solo lectura: no persiste nada, no cambia
 * cálculos fiscales y no incluye PII (ni razón social, ni RUC, ni
 * descripciones de ítems). Segmenta por empresa/período y clasifica cada
 * casillero visible como calculado, provisional, manual o sin fuente.
 */
final readonly class Form104Coverage
{
    /**
     * @param  array<string, mixed>  $company
     * @param  array<string, mixed>  $period
     * @param  array<string, mixed>|null  $declaration
     * @param  array<string, int|bool>  $summary
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $documents
     * @param  list<array<string, mixed>>  $rates
     * @param  array<string, mixed>  $reconciliation
     * @param  list<array<string, mixed>>  $gaps
     * @param  array{ready: bool, blockers: list<string>}  $closure
     * @param  array{has_differences: bool, differences: list<array<string, mixed>>}|null  $comparison
     */
    public function __construct(
        public string $source,
        public array $company,
        public array $period,
        public ?array $declaration,
        public array $summary,
        public array $lines,
        public array $documents,
        public array $rates,
        public array $reconciliation,
        public array $gaps,
        public array $closure,
        public ?array $comparison,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'company' => $this->company,
            'period' => $this->period,
            'declaration' => $this->declaration,
            'summary' => $this->summary,
            'lines' => $this->lines,
            'documents' => $this->documents,
            'rates' => $this->rates,
            'reconciliation' => $this->reconciliation,
            'gaps' => $this->gaps,
            'closure' => $this->closure,
            'comparison' => $this->comparison,
        ];
    }
}
