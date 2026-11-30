<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada concepto de retención pertenece a una tabla publicada.
 *
 * `code` sigue siendo el **código del Anexo (ATS)**; el campo del Formulario
 * 103 se guarda aparte porque la tabla oficial los distingue (`314` es el campo
 * y `314A`…`314D` son los códigos).
 *
 * `rate` pasa a ser opcional: 48 de los 127 conceptos no tienen una tarifa
 * única, sino una expresión («25 o 37», «0 al 37», «2/mil») que se resuelve por
 * caso en `retention_rate_options`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retention_rates', function (Blueprint $table): void {
            $table->foreignId('retention_rate_table_id')
                ->nullable()
                ->after('id')
                ->constrained('retention_rate_tables')
                ->cascadeOnDelete();

            $table->string('form_103_field', 64)->nullable()->after('code');
            $table->string('rate_kind', 16)->default('fixed')->after('rate');
            $table->string('rate_expression', 200)->nullable()->after('rate_kind');
            $table->boolean('changed_in_publication')->default(false)->after('rate_expression');

            $table->index(['retention_rate_table_id', 'code'], 'retention_rates_table_code_index');
        });

        Schema::table('retention_rates', function (Blueprint $table): void {
            $table->decimal('rate', 9, 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('retention_rates', function (Blueprint $table): void {
            $table->dropIndex('retention_rates_table_code_index');
            $table->dropConstrainedForeignId('retention_rate_table_id');
            $table->dropColumn(['form_103_field', 'rate_kind', 'rate_expression', 'changed_in_publication']);
        });

        Schema::table('retention_rates', function (Blueprint $table): void {
            $table->decimal('rate', 9, 6)->nullable(false)->change();
        });
    }
};
