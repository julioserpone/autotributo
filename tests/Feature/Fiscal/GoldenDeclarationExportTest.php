<?php

declare(strict_types=1);

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Enums\DeclarationStatus;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Fiscal\Support\DeclarationChecksum;
use App\Domain\Reporting\Services\DeclarationExcelBuilder;
use App\Domain\Reporting\Services\DeclarationPdfRenderer;
use App\Domain\Reporting\Support\FiscalFormat;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Smalot\PdfParser\Parser as PdfParser;

uses(RefreshDatabase::class);

/**
 * 12 escenarios dorados (F5-08): cada uno fija el formulario completo de una
 * declaración sintética y verifica que el PDF y el Excel reproducen todas sus
 * cifras sin recalcularlas.
 *
 * Los fixtures viven en `tests/Fixtures/golden/{104,103,102}/`; su procedencia
 * y estado de revisión contable están en `tests/Fixtures/golden/README.md`.
 */
dataset('golden declarations', function (): array {
    $files = glob(dirname(__DIR__, 2).'/Fixtures/golden/*/*.json') ?: [];
    sort($files);
    $cases = [];

    foreach ($files as $file) {
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $cases[basename(dirname($file)).'/'.basename($file)] = [$data];
    }

    return $cases;
});

function goldenAssertNoFloats(mixed $value, string $path = 'payload'): void
{
    if (is_float($value)) {
        throw new RuntimeException("Valor float en {$path}: las cifras fiscales van en centavos enteros.");
    }

    if (! is_array($value)) {
        return;
    }

    foreach ($value as $key => $item) {
        goldenAssertNoFloats($item, $path.'.'.$key);
    }
}

function goldenNormalize(string $text): string
{
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

/**
 * @return list<list<mixed>>
 */
function goldenSheetRows(Worksheet $sheet, int $columns): array
{
    $rows = [];

    for ($row = 1; $row <= $sheet->getHighestDataRow(); $row++) {
        $values = [];

        for ($column = 1; $column <= $columns; $column++) {
            $values[] = $sheet->getCell([$column, $row])->getValue();
        }

        $rows[] = $values;
    }

    return $rows;
}

it('reproduce el formulario completo en PDF y Excel para cada escenario dorado', function (array $golden): void {
    goldenAssertNoFloats($golden['payload']);

    $tenant = Tenant::factory()->create([
        'slug' => 'golden-'.md5($golden['scenario']),
        'name' => 'Estudio Contable Exportación',
        'settings' => [
            'branding' => [
                'studio_name' => 'Estudio Contable Exportación',
                'primary_color' => '#1d4ed8',
                'responsible_name' => 'María Contadora',
                'responsible_title' => 'Contadora pública autorizada',
            ],
        ],
    ]);
    app(TenantContext::class)->initialize($tenant);

    $user = User::factory()->create(['name' => 'María Contadora']);

    $company = Company::factory()->create([
        'tenant_id' => $tenant->id,
        'ruc' => $golden['payload']['company']['ruc'],
        'legal_name' => $golden['payload']['company']['legal_name'],
    ]);

    $payload = $golden['payload'];

    $declaration = TaxDeclaration::query()->create([
        'tenant_id' => $tenant->id,
        'company_id' => $company->id,
        'form_code' => $golden['form_code'],
        'year' => $golden['period']['year'],
        'month' => $golden['period']['month'],
        'period_kind' => PeriodKind::fromValue($golden['period']['period_kind']),
        'version' => 1,
        'status' => DeclarationStatus::Approved,
        'payload' => $payload,
        'checksum' => DeclarationChecksum::of($payload),
        'approved_by' => $user->id,
        'approved_at' => now(),
    ]);

    expect($declaration->checksum)->toBe(DeclarationChecksum::of($payload));

    // Invariantes contables del escenario.
    if ($golden['form_code'] === '102') {
        $total = array_sum(array_map(
            static fn (array $line): int => (int) ($line['total_cents'] ?? 0),
            $payload['lines'],
        ));

        expect($total)->toBe((int) $payload['caps']['global_total_cents'])
            ->and($payload['caps']['excess_cents'])
            ->toBe(max(0, (int) $payload['caps']['global_total_cents'] - (int) $payload['caps']['global_cap_cents']));
    }

    if ($golden['form_code'] === '103') {
        $base = array_sum(array_column($payload['lines'], 'base_cents'));
        $retained = array_sum(array_column($payload['lines'], 'retained_cents'));

        expect($base)->toBeGreaterThan(0)->and($retained)->toBeGreaterThan(0);
    }

    if ($golden['form_code'] === '104') {
        $byField = [];

        foreach ($payload['lines'] as $line) {
            $byField[$line['field']] = $line;
        }

        expect($byField)->toHaveKeys(['401', '411', '421', '499', '601', '620', '902', '999'])
            ->and(count($payload['lines']))->toBeGreaterThan(100)
            ->and($byField['902']['value_cents'])->toBe($byField['999']['value_cents']);
    }

    // PDF: cada casillero visible con su cifra formateada.
    $rendered = app(DeclarationPdfRenderer::class)->render($declaration);
    $text = goldenNormalize((new PdfParser)->parseContent($rendered['pdf'])->getText());

    expect($rendered['pdf'])->toStartWith('%PDF-')
        ->and($text)->toContain('Estudio Contable Exportación')
        ->and($text)->toContain((string) $payload['company']['ruc'])
        ->and($text)->toContain((string) $payload['company']['legal_name'])
        ->and($text)->toContain('María Contadora')
        ->and($text)->toContain('Contadora pública autorizada');

    if ($golden['form_code'] === '104') {
        foreach ($payload['lines'] as $line) {
            if (($line['visible'] ?? true) === false) {
                continue;
            }

            $field = (string) $line['field'];
            $label = (string) $line['label'];

            expect($text)->toContain(goldenNormalize($field.' '.$label));

            $expectedValue = $line['data_type'] === 'rate'
                ? FiscalFormat::rate(is_string($line['rate'] ?? null) ? $line['rate'] : null)
                : FiscalFormat::cents(is_int($line['value_cents'] ?? null) ? $line['value_cents'] : null);

            expect($text)->toContain($expectedValue);
        }

        foreach ($byField as $line) {
            if (($line['overridden'] ?? false) === true) {
                expect($text)->toContain('Confirmado por el contador');
            }
        }
    } elseif ($golden['form_code'] === '103') {
        foreach ($payload['lines'] as $line) {
            expect($text)->toContain((string) $line['retention_code'])
                ->and($text)->toContain(FiscalFormat::cents((int) $line['base_cents']))
                ->and($text)->toContain(FiscalFormat::cents((int) $line['retained_cents']));
        }

        expect($text)->toContain('Total retenido');
    } else {
        foreach ($payload['lines'] as $line) {
            expect($text)->toContain((string) $line['category_code'])
                ->and($text)->toContain((string) $line['category_name'])
                ->and($text)->toContain(FiscalFormat::cents((int) $line['total_cents']));
        }

        expect($text)->toContain('Tope global de gastos personales')
            ->and($text)->toContain(FiscalFormat::cents((int) $payload['caps']['global_cap_cents']))
            ->and($text)->toContain(FiscalFormat::cents((int) $payload['caps']['excess_cents']));
    }

    foreach ($payload['validation_findings'] ?? [] as $finding) {
        expect($text)->toContain((string) $finding['message']);
    }

    // Excel: hoja Detalle con el formulario completo, cifra por cifra.
    $built = app(DeclarationExcelBuilder::class)->build($declaration);
    $path = tempnam(sys_get_temp_dir(), 'golden-xlsx-');
    file_put_contents($path, $built['binary']);
    $spreadsheet = IOFactory::load($path);
    unlink($path);

    expect($spreadsheet->getSheetNames())->toBe(['Resumen', 'Detalle', 'Comprobantes']);

    $summary = $spreadsheet->getSheetByName('Resumen');
    $detail = $spreadsheet->getSheetByName('Detalle');
    $documents = $spreadsheet->getSheetByName('Comprobantes');

    expect($summary)->not->toBeNull()->and($detail)->not->toBeNull()->and($documents)->not->toBeNull();

    expect((string) $summary->getCell('A1')->getValue())->toContain('Formulario '.$golden['form_code'])
        ->and((string) $summary->getCell('B2')->getValue())->toBe('Estudio Contable Exportación')
        ->and((string) $summary->getCell('B3')->getValue())->toBe((string) $payload['company']['legal_name'])
        ->and((string) $summary->getCell('B4')->getValue())->toBe((string) $payload['company']['ruc'])
        ->and((string) $summary->getCell('B12')->getValue())->toBe('María Contadora');

    if ($golden['form_code'] === '104') {
        $rows = goldenSheetRows($detail, 7);

        expect($rows[0])->toBe(['Casillero', 'Sección', 'Etiqueta', 'Valor', 'Valor (centavos)', 'Estado', 'Nota'])
            ->and(count($rows) - 1)->toBe(count($payload['lines']));

        foreach ($payload['lines'] as $index => $line) {
            $row = $rows[$index + 1];
            $cents = is_int($line['value_cents'] ?? null) ? $line['value_cents'] : null;

            expect($row[0])->toBe((string) $line['field'])
                ->and($row[1])->toBe((string) $line['section'])
                ->and($row[2])->toBe((string) $line['label'])
                ->and((int) $row[4])->toBe($cents ?? 0)
                ->and((string) $row[5])->toBe(match (true) {
                    ($line['overridden'] ?? false) === true => 'Confirmado',
                    ($line['unavailable'] ?? false) === true => 'Pendiente',
                    ($line['manual'] ?? false) === true => 'Manual',
                    ($line['requires_signoff'] ?? false) === true => 'Requiere firma',
                    default => 'Calculado',
                })
                ->and((string) $row[6])->toBe((string) ($line['note'] ?? ''));

            if ($line['data_type'] === 'rate') {
                expect((string) $row[3])->toBe($line['rate'] ?? '—');
            } elseif ($cents !== null) {
                expect((float) $row[3])->toBe((float) ($cents / 100));
            } else {
                expect((string) $row[3])->toBe('—');
            }
        }
    } elseif ($golden['form_code'] === '103') {
        $rows = goldenSheetRows($detail, 7);

        expect($rows[0])->toBe(['Tipo de impuesto', 'Código de retención', 'Base', 'Base (centavos)', 'Retenido', 'Retenido (centavos)', 'Comprobantes'])
            ->and(count($rows) - 1)->toBe(count($payload['lines']));

        foreach ($payload['lines'] as $index => $line) {
            $row = $rows[$index + 1];

            expect($row[0])->toBe((string) $line['tax_type'])
                ->and($row[1])->toBe((string) $line['retention_code'])
                ->and((float) $row[2])->toBe((float) ($line['base_cents'] / 100))
                ->and((int) $row[3])->toBe((int) $line['base_cents'])
                ->and((float) $row[4])->toBe((float) ($line['retained_cents'] / 100))
                ->and((int) $row[5])->toBe((int) $line['retained_cents'])
                ->and((int) $row[6])->toBe((int) $line['documents_count']);
        }
    } else {
        $rows = goldenSheetRows($detail, 5);

        expect($rows[0])->toBe(['Código', 'Categoría', 'Total', 'Total (centavos)', 'Comprobantes'])
            ->and(count($rows) - 1)->toBe(count($payload['lines']));

        foreach ($payload['lines'] as $index => $line) {
            $row = $rows[$index + 1];

            expect($row[0])->toBe((string) $line['category_code'])
                ->and($row[1])->toBe((string) $line['category_name'])
                ->and((float) $row[2])->toBe((float) ($line['total_cents'] / 100))
                ->and((int) $row[3])->toBe((int) $line['total_cents'])
                ->and((int) $row[4])->toBe((int) $line['documents_count']);
        }
    }

    expect((string) $documents->getCell('A1')->getValue())->toBe('Tipo');

    app(TenantContext::class)->end();
})->with('golden declarations');
