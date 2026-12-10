<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F5-09d: relación entre una nota de crédito/débito y su documento modificado.
 *
 * El parser ya lee `numDocModificado` (`clavesRelacionadas`), pero
 * `PersistSriFiscalDocument` lo descartaba. La relación se guarda por clave de
 * acceso del documento modificado (el identificador estable del SRI) para que
 * el borrador del 104 pueda aplicar los ajustes de NC/ND sin inferir la
 * tarjeta del comprobante por número y fecha.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_document_relations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('source_fiscal_document_id')->comment('Nota de crédito o débito')->constrained('fiscal_documents')->cascadeOnDelete();
            $table->char('related_access_key', 49)->comment('Clave de acceso del documento modificado');
            $table->string('relation_type', 20)->comment('credit_note | debit_note');
            $table->string('reason', 300)->nullable()->comment('Motivo declarado en el XML (infoNotaModificada)');
            $table->timestamps();

            $table->unique(
                ['source_fiscal_document_id', 'related_access_key'],
                'fiscal_document_relations_unique',
            );
            $table->index(
                ['tenant_id', 'related_access_key'],
                'fiscal_document_relations_related_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_document_relations');
    }
};
