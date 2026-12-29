<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Services;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Reporting\Support\FiscalFormat;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;

/**
 * Genera el PDF de una declaración desde su `payload` inmutable (US-27).
 *
 * El PDF incluye el logo/nombre del estudio, el período, el RUC, todos los
 * casilleros visibles de la foto declarada y la firma del responsable. Las
 * cifras salen exclusivamente del payload persistido, nunca de un recálculo.
 */
final readonly class DeclarationPdfRenderer
{
    public function __construct(private ExportBranding $branding) {}

    /**
     * @return array{
     *     html: string,
     *     pdf: string,
     *     branding: array{studio_name: string, logo_data_uri: string|null, primary_color: string, responsible_name: string, responsible_title: string},
     * }
     */
    public function render(TaxDeclaration $declaration): array
    {
        $payload = is_array($declaration->payload) ? $declaration->payload : [];
        $company = is_array($payload['company'] ?? null) ? $payload['company'] : [];
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        $branding = $this->branding->for($declaration);

        $companyModel = $declaration->company;
        $legalName = is_string($company['legal_name'] ?? null)
            ? $company['legal_name']
            : ($companyModel instanceof Company ? $companyModel->legal_name : 'Contribuyente');
        $ruc = is_string($company['ruc'] ?? null)
            ? $company['ruc']
            : ($companyModel instanceof Company ? $companyModel->ruc : '');

        $periodLabel = is_string($period['period_label'] ?? null)
            ? $period['period_label']
            : $declaration->periodLabel();

        $html = view('reports.declaration-pdf', [
            'branding' => $branding,
            'declaration' => $declaration,
            'company' => ['legal_name' => $legalName, 'ruc' => $ruc],
            'period' => [
                'label' => $periodLabel,
                'from' => is_string($period['from'] ?? null) ? $period['from'] : null,
                'to' => is_string($period['to'] ?? null) ? $period['to'] : null,
                'year' => (int) $declaration->year,
                'month' => (int) $declaration->month,
            ],
            'resolution' => is_string($period['resolution'] ?? null) ? $period['resolution'] : null,
            'sections' => $this->sections($payload, $declaration),
            'statusLabel' => $declaration->status->label(),
            'generatedAt' => Carbon::now()->format('d/m/Y H:i'),
            'signatureDate' => ($declaration->approved_at ?? Carbon::now())->format('d/m/Y'),
            'validationFindings' => $this->validationFindings($payload),
        ])->render();

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsHtml5ParserEnabled(true);
        $options->setDefaultFont('DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return [
            'html' => $html,
            'pdf' => $dompdf->output() ?? '',
            'branding' => $branding,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function validationFindings(array $payload): array
    {
        $findings = is_array($payload['validation_findings'] ?? null) ? $payload['validation_findings'] : [];
        $messages = [];

        foreach ($findings as $finding) {
            if (is_array($finding) && is_string($finding['message'] ?? null)) {
                $messages[] = $finding['message'];
            }
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{key: string, title: string, lines: list<array{field: string, label: string, value: string, note: string|null, overridden: bool}>}>
     */
    private function sections(array $payload, TaxDeclaration $declaration): array
    {
        if ($declaration->form_code === '102') {
            $sections = [$this->genericSection($payload, $declaration)];
            $caps = $this->capsSection($payload);

            if ($caps !== null) {
                $sections[] = $caps;
            }

            return $sections;
        }

        if ($declaration->form_code !== '104') {
            return [$this->genericSection($payload, $declaration)];
        }

        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        $titles = [];

        $official = is_array($payload['official_form'] ?? null) ? $payload['official_form'] : [];
        $rawSections = is_array($official['sections'] ?? null) ? $official['sections'] : [];

        foreach ($rawSections as $section) {
            if (is_array($section) && is_string($section['key'] ?? null) && is_string($section['title'] ?? null)) {
                $titles[$section['key']] = $section['title'];
            }
        }

        $grouped = [];

        foreach ($lines as $line) {
            if (! is_array($line) || ($line['visible'] ?? true) === false) {
                continue;
            }

            $key = is_string($line['section'] ?? null) ? $line['section'] : 'general';
            $grouped[$key] ??= [];
            $grouped[$key][] = $this->formatLine104($line);
        }

        $result = [];

        foreach ($grouped as $key => $sectionLines) {
            $result[] = [
                'key' => (string) $key,
                'title' => $titles[$key] ?? strtoupper((string) $key),
                'lines' => $sectionLines,
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{key: string, title: string, lines: list<array{field: string, label: string, value: string, note: string|null, overridden: bool}>}
     */
    private function genericSection(array $payload, TaxDeclaration $declaration): array
    {
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        $formatted = [];
        $formCode = $declaration->form_code;
        $title = match ($formCode) {
            '103' => 'Retenciones practicadas',
            '102' => 'Gastos personales',
            default => 'Detalle de la declaración',
        };
        $totalBase = 0;
        $totalRetained = 0;
        $retentionLines = 0;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            if ($formCode === '103') {
                $code = $this->text($line['retention_code'] ?? null);
                $taxType = $this->text($line['tax_type'] ?? null);
                $baseCents = $line['base_cents'] ?? null;
                $retainedCents = $line['retained_cents'] ?? null;
                $base = $this->cents($baseCents);
                $count = (int) ($line['documents_count'] ?? 0);

                if (is_int($baseCents)) {
                    $totalBase += $baseCents;
                }

                if (is_int($retainedCents)) {
                    $totalRetained += $retainedCents;
                }

                $retentionLines++;

                $formatted[] = [
                    'field' => $code,
                    'label' => sprintf('%s · Base %s · %d comprobantes', $taxType, $base, $count),
                    'value' => $this->cents($retainedCents),
                    'note' => null,
                    'overridden' => false,
                ];

                continue;
            }

            if ($formCode === '102') {
                $code = $this->text($line['category_code'] ?? null);
                $name = $this->text($line['category_name'] ?? null);
                $count = (int) ($line['documents_count'] ?? 0);

                $formatted[] = [
                    'field' => $code,
                    'label' => sprintf('%s · %d comprobantes', $name, $count),
                    'value' => $this->cents($line['total_cents'] ?? null),
                    'note' => null,
                    'overridden' => false,
                ];

                continue;
            }

            $formatted[] = [
                'field' => $this->text($line['field'] ?? $line['line_code'] ?? null),
                'label' => $this->text($line['label'] ?? null),
                'value' => $this->cents($line['value_cents'] ?? null),
                'note' => is_string($line['note'] ?? null) && $line['note'] !== '' ? $line['note'] : null,
                'overridden' => ($line['overridden'] ?? false) === true,
            ];
        }

        if ($formCode === '103' && $retentionLines > 0) {
            $formatted[] = [
                'field' => 'Total',
                'label' => 'Total base retenida',
                'value' => FiscalFormat::cents($totalBase),
                'note' => null,
                'overridden' => false,
            ];
            $formatted[] = [
                'field' => 'Total',
                'label' => 'Total retenido',
                'value' => FiscalFormat::cents($totalRetained),
                'note' => null,
                'overridden' => false,
            ];
        }

        return [
            'key' => 'general',
            'title' => $title,
            'lines' => $formatted,
        ];
    }

    /**
     * Resumen de topes del Formulario 102.
     *
     * @param  array<string, mixed>  $payload
     * @return array{key: string, title: string, lines: list<array{field: string, label: string, value: string, note: string|null, overridden: bool}>}|null
     */
    private function capsSection(array $payload): ?array
    {
        $caps = is_array($payload['caps'] ?? null) ? $payload['caps'] : [];

        if ($caps === []) {
            return null;
        }

        $rows = [
            ['Tope', 'Total gastos personales', $caps['global_total_cents'] ?? null],
            ['Tope', 'Tope global de gastos personales', $caps['global_cap_cents'] ?? null],
            ['Exceso', 'Exceso sobre el tope global', $caps['excess_cents'] ?? null],
            ['Tope', 'Tope de enfermedad catastrófica', $caps['catastrophic_cap_cents'] ?? null],
        ];
        $formatted = [];

        foreach ($rows as [$field, $label, $value]) {
            if (! is_int($value)) {
                continue;
            }

            $formatted[] = [
                'field' => $field,
                'label' => $label,
                'value' => FiscalFormat::cents($value),
                'note' => null,
                'overridden' => false,
            ];
        }

        if ($formatted === []) {
            return null;
        }

        return [
            'key' => 'caps',
            'title' => 'Resumen de topes',
            'lines' => $formatted,
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{field: string, label: string, value: string, note: string|null, overridden: bool}
     */
    private function formatLine104(array $line): array
    {
        $field = $this->text($line['field'] ?? null);
        $label = $this->text($line['label'] ?? null);
        $label = $label === '' ? $field : $label;
        $dataType = $this->text($line['data_type'] ?? null);

        if ($dataType === 'rate') {
            $rate = $line['rate'] ?? null;
            $value = is_string($rate) && $rate !== '' ? FiscalFormat::rate($rate) : '—';
        } else {
            $value = $this->cents($line['value_cents'] ?? null);
        }

        return [
            'field' => $field,
            'label' => $label,
            'value' => $value,
            'note' => is_string($line['note'] ?? null) && $line['note'] !== '' ? $line['note'] : null,
            'overridden' => ($line['overridden'] ?? false) === true,
        ];
    }

    private function cents(mixed $value): string
    {
        return is_int($value) ? FiscalFormat::cents($value) : '—';
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
