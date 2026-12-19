<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F5-09c · Naturaleza IVA explícita por ítem del comprobante.
 *
 * La naturaleza no se deduce de `codigoPorcentaje` ni de la tarifa: cada línea
 * guarda el valor confirmado por una persona (`iva_nature`) con su revisión
 * (`iva_nature_status`, `iva_nature_reviewed_by/at`) y la nota de respaldo.
 * `period_aggregates` gana la dimensión `iva_nature` para materializar los
 * confirmados por dirección y naturaleza sin mezclarlos con los agregados de
 * cabecera (que quedan con `iva_nature = ''`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_document_items', function (Blueprint $table): void {
            $table->string('iva_nature', 40)->nullable();
            $table->string('iva_nature_status', 16)->default('pending');
            $table->string('iva_nature_note', 500)->nullable();
            $table->foreignId('iva_nature_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('iva_nature_reviewed_at')->nullable();
            $table->index(['tenant_id', 'iva_nature_status']);
        });

        Schema::table('period_aggregates', function (Blueprint $table): void {
            $table->string('iva_nature', 40)->default('')->after('direction');

            $table->dropUnique('period_aggregates_unique_bucket');
            $table->unique(
                ['fiscal_period_id', 'direction', 'document_type', 'payment_type', 'tax_code', 'sri_percentage_code', 'rate', 'iva_nature'],
                'period_aggregates_unique_bucket',
            );
        });
    }

    public function down(): void
    {
        Schema::table('period_aggregates', function (Blueprint $table): void {
            $table->dropUnique('period_aggregates_unique_bucket');
            $table->unique(
                ['fiscal_period_id', 'direction', 'document_type', 'payment_type', 'tax_code', 'sri_percentage_code', 'rate'],
                'period_aggregates_unique_bucket',
            );
            $table->dropColumn('iva_nature');
        });

        Schema::table('fiscal_document_items', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'iva_nature_status']);
            $table->dropConstrainedForeignId('iva_nature_reviewed_by');
            $table->dropColumn(['iva_nature', 'iva_nature_status', 'iva_nature_note', 'iva_nature_reviewed_at']);
        });
    }
};
