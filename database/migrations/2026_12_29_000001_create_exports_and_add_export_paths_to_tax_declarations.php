<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F5-08 · Exportaciones de declaraciones (PDF/Excel) y firma contable.
 *
 * Cada solicitud de exportación vive en `exports` con su estado, el
 * artefacto en almacenamiento y la huella del contenido exportado. En
 * `tax_declarations` se conservan las rutas del último PDF/XLSX generados
 * para que la tabla de declaraciones pueda mostrarlos sin recorrer el
 * histórico de exportaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exports', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('tax_declaration_id')->constrained('tax_declarations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 32);
            $table->string('status', 16)->default('queued');
            $table->string('disk', 32)->default('exports');
            $table->string('path', 512)->nullable();
            $table->string('filename', 160)->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('checksum', 64)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'company_id'], 'exports_tenant_company_index');
            $table->index(
                ['tenant_id', 'tax_declaration_id', 'type', 'status'],
                'exports_declaration_type_status_index',
            );
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->string('pdf_path', 512)->nullable()->after('checksum');
            $table->string('xlsx_path', 512)->nullable()->after('pdf_path');
        });
    }

    public function down(): void
    {
        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->dropColumn(['pdf_path', 'xlsx_path']);
        });

        Schema::dropIfExists('exports');
    }
};
