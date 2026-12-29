<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Services;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\Reporting\Support\FiscalFormat;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Genera el Excel de una declaración (US-27 / F5-08).
 *
 * Siempre incluye tres hojas:
 * - `Resumen`: identificación del estudio/contribuyente y principales totales;
 * - `Detalle`: un renglón por casillero (o rubro del 103/102) con su cifra;
 * - `Comprobantes`: los comprobantes del período que sustentan la declaración.
 *
 * Las cifras salen del `payload` persistido; la hoja de comprobantes consulta
 * `fiscal_documents` del mismo tenant y empresa.
 */
final readonly class DeclarationExcelBuilder
{
    public function __construct(private ExportBranding $branding) {}

    /**
     * @return array{binary: string, sheets: list<string>, branding: array{studio_name: string, logo_data_uri: string|null, primary_color: string, responsible_name: string, responsible_title: string}}
     */
    public function build(TaxDeclaration $declaration): array
    {
        $payload = is_array($declaration->payload) ? $declaration->payload : [];
        $branding = $this->branding->for($declaration);
        $company = $this->companyData($declaration, $payload);

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator($branding['studio_name'])
            ->setTitle(sprintf('Formulario %s %s', $declaration->form_code, $company['ruc']));

        $summary = $spreadsheet->getActiveSheet();
        $summary->setTitle('Resumen');
        $this->fillSummary($summary, $declaration, $payload, $branding, $company);

        $detail = $spreadsheet->createSheet();
        $detail->setTitle('Detalle');
        $this->fillDetail($detail, $declaration, $payload);

        $documents = $spreadsheet->createSheet();
        $documents->setTitle('Comprobantes');
        $this->fillDocuments($documents, $declaration, $payload);

        foreach ([$summary, $detail, $documents] as $sheet) {
            $sheet->freezePane('A2');
        }

        $spreadsheet->setActiveSheetIndex(0);

        $temporary = tempnam(sys_get_temp_dir(), 'declaration-xlsx-');

        if ($temporary === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal para el Excel.');
        }

        try {
            (new Xlsx($spreadsheet))->save($temporary);
            $binary = file_get_contents($temporary);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        if ($binary === false) {
            throw new RuntimeException('No se pudo leer el Excel generado.');
        }

        return [
            'binary' => $binary,
            'sheets' => ['Resumen', 'Detalle', 'Comprobantes'],
            'branding' => $branding,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{legal_name: string, ruc: string, public_id: string}
     */
    private function companyData(TaxDeclaration $declaration, array $payload): array
    {
        $company = is_array($payload['company'] ?? null) ? $payload['company'] : [];
        $model = $declaration->company;

        return [
            'legal_name' => is_string($company['legal_name'] ?? null)
                ? $company['legal_name']
                : ($model instanceof Company ? $model->legal_name : 'Contribuyente'),
            'ruc' => is_string($company['ruc'] ?? null)
                ? $company['ruc']
                : ($model instanceof Company ? $model->ruc : ''),
            'public_id' => is_string($company['public_id'] ?? null)
                ? $company['public_id']
                : ($model instanceof Company ? $model->public_id : ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{studio_name: string, logo_data_uri: string|null, primary_color: string, responsible_name: string, responsible_title: string}  $branding
     * @param  array{legal_name: string, ruc: string, public_id: string}  $company
     */
    private function fillSummary(
        Worksheet $sheet,
        TaxDeclaration $declaration,
        array $payload,
        array $branding,
        array $company,
    ): void {
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        $periodLabel = is_string($period['period_label'] ?? null)
            ? $period['period_label']
            : $declaration->periodLabel();

        $sheet->setCellValue('A1', sprintf('Formulario %s · %s', $declaration->form_code, $branding['studio_name']));
        $sheet->mergeCells('A1:C1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1D4ED8');
        $sheet->getStyle('A1')->getFont()->getColor()->setARGB('FFFFFFFF');

        $rows = [
            ['Estudio', $branding['studio_name']],
            ['Contribuyente', $company['legal_name']],
            ['RUC', $company['ruc'], DataType::TYPE_STRING],
            ['Formulario', $declaration->form_code, DataType::TYPE_STRING],
            ['Período', $periodLabel],
            ['Desde', is_string($period['from'] ?? null) ? $period['from'] : '—'],
            ['Hasta', is_string($period['to'] ?? null) ? $period['to'] : '—'],
            ['Versión', (string) $declaration->version],
            ['Estado', $declaration->status->label()],
            ['Huella SHA-256', $declaration->checksum ?? '—'],
            ['Responsable', $branding['responsible_name']],
            ['Generado', Carbon::now()->format('Y-m-d H:i')],
        ];

        $rowIndex = 2;

        foreach ($rows as $row) {
            $sheet->setCellValueExplicit('A'.$rowIndex, (string) $row[0], DataType::TYPE_STRING);
            $sheet->getStyle('A'.$rowIndex)->getFont()->setBold(true);
            $sheet->setCellValueExplicit('B'.$rowIndex, (string) $row[1], ($row[2] ?? DataType::TYPE_STRING));
            $rowIndex++;
        }

        $rowIndex++;
        $sheet->setCellValue('A'.$rowIndex, 'Principales totales');
        $sheet->getStyle('A'.$rowIndex)->getFont()->setBold(true);
        $rowIndex++;

        foreach ($this->summaryTotals($declaration, $payload) as $total) {
            $sheet->setCellValueExplicit('A'.$rowIndex, $total['label'], DataType::TYPE_STRING);
            if ($total['cents'] !== null) {
                $this->writeMoney($sheet, 'B'.$rowIndex, $total['cents']);
            } else {
                $sheet->setCellValueExplicit('B'.$rowIndex, $total['value'], DataType::TYPE_STRING);
            }
            $rowIndex++;
        }

        $sheet->getColumnDimension('A')->setWidth(34);
        $sheet->getColumnDimension('B')->setWidth(46);
        $sheet->getColumnDimension('C')->setWidth(8);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{label: string, cents: int|null, value: string}>
     */
    private function summaryTotals(TaxDeclaration $declaration, array $payload): array
    {
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];

        if ($declaration->form_code === '104') {
            $byField = [];

            foreach ($lines as $line) {
                if (is_array($line) && is_string($line['field'] ?? null)) {
                    $byField[$line['field']] = $line;
                }
            }

            $fields = ['401', '411', '421', '419', '429', '499', '500', '529', '564', '601', '602', '615', '620', '799', '802', '859', '902', '999'];
            $totals = [];

            foreach ($fields as $field) {
                $field = (string) $field;

                if (! array_key_exists($field, $byField)) {
                    continue;
                }

                $line = $byField[$field];
                $cents = is_int($line['value_cents'] ?? null) ? $line['value_cents'] : null;

                $totals[] = [
                    'label' => $field.' · '.$this->label($line),
                    'cents' => $cents,
                    'value' => $cents !== null ? FiscalFormat::cents($cents) : '—',
                ];
            }

            return $totals;
        }

        if ($declaration->form_code === '103') {
            $totalRetained = 0;
            $totalBase = 0;

            foreach ($lines as $line) {
                if (is_array($line)) {
                    $totalBase += (int) ($line['base_cents'] ?? 0);
                    $totalRetained += (int) ($line['retained_cents'] ?? 0);
                }
            }

            return [
                ['label' => 'Base total retenida', 'cents' => $totalBase, 'value' => FiscalFormat::cents($totalBase)],
                ['label' => 'Total retenido', 'cents' => $totalRetained, 'value' => FiscalFormat::cents($totalRetained)],
            ];
        }

        $caps = is_array($payload['caps'] ?? null) ? $payload['caps'] : [];
        $total = is_int($caps['global_total_cents'] ?? null) ? $caps['global_total_cents'] : 0;
        $cap = is_int($caps['global_cap_cents'] ?? null) ? $caps['global_cap_cents'] : 0;
        $excess = is_int($caps['excess_cents'] ?? null) ? $caps['excess_cents'] : 0;

        return [
            ['label' => 'Total gastos personales', 'cents' => $total, 'value' => FiscalFormat::cents($total)],
            ['label' => 'Tope global', 'cents' => $cap, 'value' => FiscalFormat::cents($cap)],
            ['label' => 'Exceso sobre el tope', 'cents' => $excess, 'value' => FiscalFormat::cents($excess)],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fillDetail(
        Worksheet $sheet,
        TaxDeclaration $declaration,
        array $payload,
    ): void {
        $headers = match ($declaration->form_code) {
            '104' => ['Casillero', 'Sección', 'Etiqueta', 'Valor', 'Valor (centavos)', 'Estado', 'Nota'],
            '103' => ['Tipo de impuesto', 'Código de retención', 'Base', 'Base (centavos)', 'Retenido', 'Retenido (centavos)', 'Comprobantes'],
            default => ['Código', 'Categoría', 'Total', 'Total (centavos)', 'Comprobantes'],
        };

        $this->writeHeader($sheet, $headers);
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        $row = 2;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            if ($declaration->form_code === '104') {
                $isRate = ($line['data_type'] ?? null) === 'rate';
                $cents = is_int($line['value_cents'] ?? null) ? $line['value_cents'] : null;

                $sheet->setCellValueExplicit('A'.$row, (string) ($line['field'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('B'.$row, (string) ($line['section'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('C'.$row, $this->label($line), DataType::TYPE_STRING);

                if ($isRate) {
                    $rate = $line['rate'] ?? null;
                    $sheet->setCellValueExplicit('D'.$row, is_string($rate) ? $rate : '—', DataType::TYPE_STRING);
                } elseif ($cents !== null) {
                    $this->writeMoney($sheet, 'D'.$row, $cents);
                    $sheet->setCellValueExplicit('E'.$row, (string) $cents, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValueExplicit('D'.$row, '—', DataType::TYPE_STRING);
                }

                $state = match (true) {
                    ($line['overridden'] ?? false) === true => 'Confirmado',
                    ($line['unavailable'] ?? false) === true => 'Pendiente',
                    ($line['manual'] ?? false) === true => 'Manual',
                    ($line['requires_signoff'] ?? false) === true => 'Requiere firma',
                    default => 'Calculado',
                };

                $sheet->setCellValueExplicit('F'.$row, $state, DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('G'.$row, is_string($line['note'] ?? null) ? $line['note'] : '', DataType::TYPE_STRING);
            } elseif ($declaration->form_code === '103') {
                $base = (int) ($line['base_cents'] ?? 0);
                $retained = (int) ($line['retained_cents'] ?? 0);

                $sheet->setCellValueExplicit('A'.$row, (string) ($line['tax_type'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('B'.$row, (string) ($line['retention_code'] ?? ''), DataType::TYPE_STRING);
                $this->writeMoney($sheet, 'C'.$row, $base);
                $sheet->setCellValueExplicit('D'.$row, (string) $base, DataType::TYPE_NUMERIC);
                $this->writeMoney($sheet, 'E'.$row, $retained);
                $sheet->setCellValueExplicit('F'.$row, (string) $retained, DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit('G'.$row, (string) (int) ($line['documents_count'] ?? 0), DataType::TYPE_NUMERIC);
            } else {
                $total = (int) ($line['total_cents'] ?? 0);

                $sheet->setCellValueExplicit('A'.$row, (string) ($line['category_code'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit('B'.$row, (string) ($line['category_name'] ?? ''), DataType::TYPE_STRING);
                $this->writeMoney($sheet, 'C'.$row, $total);
                $sheet->setCellValueExplicit('D'.$row, (string) $total, DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit('E'.$row, (string) (int) ($line['documents_count'] ?? 0), DataType::TYPE_NUMERIC);
            }

            $row++;
        }

        $this->autosize($sheet, count($headers));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function fillDocuments(
        Worksheet $sheet,
        TaxDeclaration $declaration,
        array $payload,
    ): void {
        $headers = [
            'Tipo',
            'Dirección',
            'Fecha de emisión',
            'Número',
            'RUC emisor',
            'Emisor',
            'RUC receptor',
            'Receptor',
            'Subtotal',
            'IVA',
            'Total',
            'Clave de acceso',
        ];

        $this->writeHeader($sheet, $headers);

        [$from, $to] = $this->periodRange($declaration, $payload);

        $query = FiscalDocument::query()
            ->where('company_id', $declaration->company_id)
            ->whereBetween('issue_date', [$from, $to])
            ->orderBy('issue_date')
            ->orderBy('id');

        if ($declaration->form_code === '103') {
            $query->where('document_type', '07')
                ->where('direction', FiscalDocument::DIRECTION_ISSUED);
        }

        $row = 2;

        foreach ($query->cursor() as $document) {
            if (! $document instanceof FiscalDocument) {
                continue;
            }

            $sheet->setCellValueExplicit('A'.$row, $document->document_type->value, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$row, (string) $document->direction, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('C'.$row, $document->issue_date?->toDateString() ?? '', DataType::TYPE_STRING);
            $sheet->setCellValueExplicit(
                'D'.$row,
                sprintf('%s-%s-%s', (string) $document->establishment, (string) $document->emission_point, (string) $document->sequential),
                DataType::TYPE_STRING,
            );
            $sheet->setCellValueExplicit('E'.$row, (string) $document->issuer_ruc, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('F'.$row, (string) $document->issuer_name, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('G'.$row, (string) ($document->receiver_ruc ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('H'.$row, (string) ($document->receiver_name ?? ''), DataType::TYPE_STRING);
            $this->writeMoney($sheet, 'I'.$row, (int) $document->subtotal_cents);
            $this->writeMoney($sheet, 'J'.$row, (int) $document->tax_cents);
            $this->writeMoney($sheet, 'K'.$row, (int) $document->total_cents);
            $sheet->setCellValueExplicit('L'.$row, (string) $document->access_key, DataType::TYPE_STRING);
            $row++;
        }

        $this->autosize($sheet, count($headers));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string}
     */
    private function periodRange(TaxDeclaration $declaration, array $payload): array
    {
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];
        $from = is_string($period['from'] ?? null) ? $period['from'] : null;
        $to = is_string($period['to'] ?? null) ? $period['to'] : null;

        if ($from !== null && $to !== null) {
            return [$from, $to];
        }

        if ($declaration->form_code === '102') {
            return [
                sprintf('%04d-01-01', (int) $declaration->year),
                sprintf('%04d-12-31', (int) $declaration->year),
            ];
        }

        $kind = $declaration->kind();
        $month = $kind->startMonth((int) $declaration->month);
        $start = Carbon::createFromDate((int) $declaration->year, $month, 1)->startOfMonth();
        $end = Carbon::createFromDate((int) $declaration->year, $kind->endMonth($month), 1)->endOfMonth();

        return [$start->toDateString(), $end->toDateString()];
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeHeader(Worksheet $sheet, array $headers): void
    {
        foreach ($headers as $index => $header) {
            $coordinate = Coordinate::stringFromColumnIndex($index + 1).'1';
            $sheet->setCellValueExplicit($coordinate, $header, DataType::TYPE_STRING);
        }

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB('FFE5E7EB');
        $sheet->getStyle('A1:'.$lastColumn.'1')->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_LEFT);
    }

    private function writeMoney(Worksheet $sheet, string $coordinate, int $cents): void
    {
        $decimal = FiscalFormat::decimal($cents) ?? '0.00';
        $sheet->setCellValueExplicit($coordinate, $decimal, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle($coordinate)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    private function autosize(Worksheet $sheet, int $columns): void
    {
        for ($index = 1; $index <= $columns; $index++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index))->setAutoSize(true);
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function label(array $line): string
    {
        $label = $line['label'] ?? '';

        return is_string($label) && $label !== '' ? $label : (string) ($line['field'] ?? '');
    }
}
