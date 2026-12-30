<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Actions\DiagnoseForm104Coverage;
use App\Domain\Fiscal\Data\Form104Coverage;
use App\Domain\Fiscal\Data\Form104Draft;
use App\Domain\Fiscal\Enums\PeriodKind;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Diagnóstico de cobertura por casillero del Formulario 104 (F5-09h).
 *
 * Uso:
 * `php artisan fiscal:form104-coverage --company={public_id} --period=YYYY-MM [--kind=monthly] [--declaration={id}] [--json]`
 *
 * El reporte es agregado y sin PII. Devuelve código distinto de cero cuando
 * el período o la declaración aún no están listos para el cierre.
 */
final class Form104CoverageCommand extends Command
{
    protected $signature = 'fiscal:form104-coverage
        {--company= : public_id de la empresa (obligatorio)}
        {--period= : Período YYYY-MM (obligatorio sin --declaration)}
        {--kind=monthly : Periodicidad: monthly, semestral o annual}
        {--declaration= : ID de una declaración persistida concreta}
        {--json : Salida JSON agregada}';

    protected $description = 'Diagnóstico agregado de cobertura por casillero del Formulario 104';

    public function handle(DiagnoseForm104Coverage $diagnose, TenantContext $context): int
    {
        if (! $context->isInitialized()) {
            $context->initializeDefault();
        }

        $companyPublicId = $this->option('company');

        if (! is_string($companyPublicId) || $companyPublicId === '') {
            $this->error('Debe indicar --company con el public_id de la empresa.');

            return self::FAILURE;
        }

        $company = Company::query()->where('public_id', $companyPublicId)->first();

        if (! $company instanceof Company) {
            $this->error('No se encontró la empresa indicada.');

            return self::FAILURE;
        }

        $declarationId = $this->option('declaration');

        if ($declarationId !== null && $declarationId !== '') {
            $declaration = TaxDeclaration::query()
                ->where('company_id', $company->id)
                ->where('form_code', Form104Draft::FORM_CODE)
                ->find((int) $declarationId);

            if (! $declaration instanceof TaxDeclaration) {
                $this->error('No se encontró la declaración 104 indicada para la empresa.');

                return self::FAILURE;
            }

            $coverage = $diagnose->forDeclaration($company, $declaration);

            return $this->report($coverage);
        }

        $period = $this->option('period');

        if (! is_string($period) || $period === '') {
            $this->error('Debe indicar --period=YYYY-MM o --declaration.');

            return self::FAILURE;
        }

        $parts = explode('-', $period);

        if (count($parts) !== 2 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1])) {
            $this->error('Período inválido. Use YYYY-MM.');

            return self::FAILURE;
        }

        $kindOption = (string) ($this->option('kind') ?? 'monthly');
        $kind = PeriodKind::tryFrom($kindOption);

        if (! $kind instanceof PeriodKind) {
            $this->error('Periodicidad inválida. Use monthly, semestral o annual.');

            return self::FAILURE;
        }

        $coverage = $diagnose->handle($company, (int) $parts[0], (int) $parts[1], $kind);

        return $this->report($coverage);
    }

    private function report(Form104Coverage $coverage): int
    {
        $data = $coverage->toArray();

        if ($this->option('json')) {
            $this->line((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $summary = $data['summary'];
            $period = $data['period'];

            $this->info(sprintf(
                'Cobertura 104 · empresa %s · período %s · fuente %s',
                $data['company']['public_id'],
                (string) ($period['period_label'] ?? ''),
                $data['source'],
            ));

            $this->table(
                ['Estado', 'Casilleros'],
                [
                    ['Calculados', (string) $summary['calculated']],
                    ['Provisionales', (string) $summary['provisional']],
                    ['Manuales', (string) $summary['manual']],
                    ['Sin fuente', (string) $summary['no_source']],
                    ['No aplica', (string) $summary['not_applicable']],
                    ['Cobertura', $summary['coverage_percent'].'%'],
                ],
            );

            if ($data['gaps'] !== []) {
                $this->table(
                    ['Carencia', 'Casilleros'],
                    array_map(
                        static fn (array $gap): array => [(string) $gap['label'], (string) $gap['count']],
                        $data['gaps'],
                    ),
                );
            }

            if ($data['closure']['blockers'] !== []) {
                $this->warn('Pendientes para habilitar el cierre: '.implode(', ', $data['closure']['blockers']));
            } else {
                $this->info('Sin pendientes bloqueantes para el cierre.');
            }
        }

        return $data['closure']['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
