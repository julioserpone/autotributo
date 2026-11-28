<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Fiscal\Actions\ActivateRetentionTable;
use App\Domain\Fiscal\Actions\CreateRetentionTable;
use App\Domain\Fiscal\Catalogs\RetentionRateExpressionParser;
use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionRateKind;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\RetentionRate;
use App\Domain\Fiscal\Models\RetentionRateTable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Precarga las tablas de porcentajes de retención 2024-2026 (ADR-0010).
 *
 * Idempotente: si ya existe la tabla para (tax_type, effective_from) se salta.
 * Las tablas se activan en orden cronológico para que la vigencia quede
 * encadenada correctamente.
 */
final class RetentionTableSeeder extends Seeder
{
    public function run(): void
    {
        // Las filas antiguas (sin tabla) se eliminan: la fuente de verdad es
        // ahora la tabla publicada.
        RetentionRate::query()->whereNull('retention_rate_table_id')->delete();

        // Re-sembrar las tablas gestionadas: se eliminan las versiones previas
        // creadas por este seeder (imported_by null y archivo del manifiesto)
        // para que la activación quede encadenada cronológicamente.
        if (is_file(base_path('storage/catalogs/retention-tables/manifest.json'))) {
            /** @var list<array<string, mixed>> $existingManifest */
            $existingManifest = json_decode((string) file_get_contents(base_path('storage/catalogs/retention-tables/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
            $files = array_column($existingManifest, 'file');

            RetentionRateTable::query()
                ->whereNull('imported_by')
                ->whereIn('source_file_name', $files)
                ->delete();
        }

        $manifestPath = base_path('storage/catalogs/retention-tables/manifest.json');

        if (! is_file($manifestPath)) {
            $this->command?->warn('No se encontró manifest.json de tablas de retención.');

            return;
        }

        /** @var list<array<string, mixed>> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $parser = app(RetentionRateExpressionParser::class);
        $create = app(CreateRetentionTable::class);
        $activate = app(ActivateRetentionTable::class);

        $grouped = [];

        foreach ($manifest as $entry) {
            $grouped[$entry['tax_type']][] = $entry;
        }

        foreach ($grouped as $taxTypeValue => $entries) {
            usort($entries, static fn (array $a, array $b): int => strcmp((string) $a['effective_from'], (string) $b['effective_from']));

            foreach ($entries as $entry) {
                $taxType = RetentionTaxType::from((string) $entry['tax_type']);
                $effectiveFrom = Carbon::parse((string) $entry['effective_from'])->startOfMonth();

                if (RetentionRateTable::query()
                    ->where('tax_type', $taxType->value)
                    ->where('effective_from', $effectiveFrom->toDateString())
                    ->exists()) {
                    continue;
                }

                $rows = $this->loadRows($entry['file'], $parser);

                $table = $create->handle(
                    taxType: $taxType,
                    effectiveFrom: \Carbon\CarbonImmutable::parse($effectiveFrom->toDateString()),
                    name: (string) $entry['name'],
                    rows: $rows,
                    sourceFileName: (string) $entry['file'],
                    sourceChecksum: null,
                    user: null,
                    notes: (string) ($entry['notes'] ?? ''),
                    status: RetentionTableStatus::Draft,
                );

                $activate->handle($table, null);

                $this->command?->line(sprintf(
                    'Tabla de retenciones: %s %s (%d filas) activada.',
                    $taxType->value,
                    $effectiveFrom->toDateString(),
                    count($rows),
                ));
            }
        }
    }

    /**
     * @return list<RetentionTableRow>
     */
    private function loadRows(string $file, RetentionRateExpressionParser $parser): array
    {
        $path = base_path('storage/catalogs/retention-tables/'.$file);

        if (! is_file($path)) {
            throw new \RuntimeException("No se encontró el CSV de la tabla: {$file}");
        }

        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new \RuntimeException("No se pudo abrir: {$file}");
        }

        $header = fgetcsv($handle);

        if ($header === false) {
            fclose($handle);

            throw new \RuntimeException("CSV vacío: {$file}");
        }

        $rows = [];

        while (($data = fgetcsv($handle)) !== false) {
            if ($data === [null] || $data === []) {
                continue;
            }

            $code = trim((string) ($data[0] ?? ''));
            $formField = trim((string) ($data[1] ?? ''));
            $rawRate = (string) ($data[2] ?? '');
            $label = trim((string) ($data[3] ?? ''));
            $changed = filter_var(trim((string) ($data[4] ?? 'false')), FILTER_VALIDATE_BOOLEAN);

            if ($code === '' || $label === '') {
                continue;
            }

            $rows[] = $parser->toRow(
                code: $code,
                label: $label,
                rawRate: $rawRate,
                form103Field: $formField === '' ? null : $formField,
                changed: $changed,
            );
        }

        fclose($handle);

        return $rows;
    }
}
