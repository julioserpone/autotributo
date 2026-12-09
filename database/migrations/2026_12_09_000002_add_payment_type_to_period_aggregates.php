<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dimensión de pago en los agregados del período.
 *
 * `payment_type` separa las ventas gravadas de contado (`cash`) de las que
 * fueron a crédito (`credit`) y de las que no tienen dato de pago
 * (`unspecified` o `mixed`). Sin esta dimensión, 480 y 481 no se pueden
 * derivar de `period_aggregates` y habría que volver a leer los comprobantes.
 *
 * Las compras y los comprobantes que no son factura quedan en `unspecified`:
 * la dimensión solo tiene sentido para las ventas gravadas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('period_aggregates', function (Blueprint $table): void {
            $table->string('payment_type', 16)->default('unspecified')->after('document_type');
        });

        Schema::table('period_aggregates', function (Blueprint $table): void {
            $table->dropUnique('period_aggregates_unique_bucket');
            $table->unique(
                ['fiscal_period_id', 'direction', 'document_type', 'payment_type', 'tax_code', 'sri_percentage_code', 'rate'],
                'period_aggregates_unique_bucket',
            );
        });
    }

    public function down(): void
    {
        Schema::table('period_aggregates', function (Blueprint $table): void {
            $table->dropUnique('period_aggregates_unique_bucket');
            $table->unique(
                ['fiscal_period_id', 'direction', 'document_type', 'tax_code', 'sri_percentage_code', 'rate'],
                'period_aggregates_unique_bucket',
            );
        });

        Schema::table('period_aggregates', function (Blueprint $table): void {
            $table->dropColumn('payment_type');
        });
    }
};
