<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas de porcentajes de retención (ADR-0010).
 *
 * Cada fila es una **publicación**: la vigencia, el estado y el archivo de
 * origen viven aquí, no en cada concepto. Una tabla por mes, año y tipo de
 * impuesto: el índice único impide crear dos para el mismo período.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retention_rate_tables', function (Blueprint $table): void {
            $table->id();
            $table->string('tax_type', 8);
            $table->string('name', 160);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedSmallInteger('revision')->default(1);
            $table->date('published_at')->nullable();
            $table->string('source_file_name', 255)->nullable();
            $table->char('source_checksum', 64)->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('imported_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('activated_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tax_type', 'effective_from'], 'retention_rate_tables_period_unique');
            $table->index(['tax_type', 'status', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_rate_tables');
    }
};
