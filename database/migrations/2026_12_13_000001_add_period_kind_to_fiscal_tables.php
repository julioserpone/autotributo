<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Periodicidad de los períodos fiscales y de las declaraciones (F5-09g).
 *
 * Hasta aquí todo período era mensual (`year` + `month`). El SRI también
 * declara el IVA de forma semestral (obligación 2021) y anual, y el rango de
 * fechas que se agrega depende de esa periodicidad. `month` sigue siendo el
 * **mes de inicio** del período y la clave única incorpora `period_kind`.
 *
 * Los registros existentes heredan `monthly`, así que ninguna declaración
 * histórica cambia de período ni de cifras.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_periods', function (Blueprint $table): void {
            $table->string('period_kind', 16)->default('monthly')->after('month');
        });

        Schema::table('fiscal_periods', function (Blueprint $table): void {
            $table->dropUnique('fiscal_periods_company_id_year_month_unique');
            $table->dropIndex('fiscal_periods_tenant_id_company_id_year_month_index');

            $table->unique(
                ['company_id', 'year', 'month', 'period_kind'],
                'fiscal_periods_company_year_month_kind_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'year', 'month', 'period_kind'],
                'fiscal_periods_period_index',
            );
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->string('period_kind', 16)->default('monthly')->after('month');
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->dropUnique('tax_declarations_version_unique');
            $table->dropIndex('tax_declarations_period_index');

            $table->unique(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'period_kind', 'version'],
                'tax_declarations_version_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'period_kind'],
                'tax_declarations_period_index',
            );
        });

        Schema::table('form104_line_overrides', function (Blueprint $table): void {
            $table->string('period_kind', 16)->default('monthly')->after('month');
        });

        Schema::table('form104_line_overrides', function (Blueprint $table): void {
            $table->dropUnique('form104_line_overrides_unique');
            $table->dropIndex('form104_line_overrides_period_index');

            $table->unique(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'period_kind', 'line_code'],
                'form104_line_overrides_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'period_kind'],
                'form104_line_overrides_period_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('form104_line_overrides', function (Blueprint $table): void {
            $table->dropUnique('form104_line_overrides_unique');
            $table->dropIndex('form104_line_overrides_period_index');
        });

        Schema::table('form104_line_overrides', function (Blueprint $table): void {
            $table->dropColumn('period_kind');

            $table->unique(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'line_code'],
                'form104_line_overrides_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month'],
                'form104_line_overrides_period_index',
            );
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->dropUnique('tax_declarations_version_unique');
            $table->dropIndex('tax_declarations_period_index');
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->dropColumn('period_kind');

            $table->unique(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'version'],
                'tax_declarations_version_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month'],
                'tax_declarations_period_index',
            );
        });

        Schema::table('fiscal_periods', function (Blueprint $table): void {
            $table->dropUnique('fiscal_periods_company_year_month_kind_unique');
            $table->dropIndex('fiscal_periods_period_index');
        });

        Schema::table('fiscal_periods', function (Blueprint $table): void {
            $table->dropColumn('period_kind');

            $table->unique(['company_id', 'year', 'month']);
            $table->index(['tenant_id', 'company_id', 'year', 'month']);
        });
    }
};
