<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formas de pago declaradas en el comprobante (bloque `<pagos>`).
 *
 * El 104 necesita separar las ventas gravadas a contado (480) de las que van a
 * crédito (481). El XML trae una fila por forma de pago con su plazo; se
 * conserva tal cual para no perder el detalle cuando una factura se paga en
 * varias partes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_document_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('fiscal_document_id')->constrained('fiscal_documents')->cascadeOnDelete();
            $table->string('payment_method', 32);
            $table->bigInteger('total_cents')->default(0);
            $table->unsignedInteger('term_days')->default(0);
            $table->date('due_date')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'fiscal_document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_document_payments');
    }
};
