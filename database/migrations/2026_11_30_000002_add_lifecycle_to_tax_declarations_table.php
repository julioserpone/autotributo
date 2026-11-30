<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F5-05 · Ciclo de vida de la declaración.
 *
 * Alinea `tax_declarations` con el modelo documentado: `supersedes_id` en
 * lugar de `previous_declaration_id`, huella `checksum` del contenido y las
 * columnas de aprobación y presentación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->renameColumn('previous_declaration_id', 'supersedes_id');
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->char('checksum', 64)->nullable()->after('payload');
            $table->foreignId('approved_by')->nullable()->after('created_by')
                ->constrained('users')->nullOnDelete();
            $table->timestampTz('approved_at')->nullable()->after('approved_by');
            $table->timestampTz('filed_at')->nullable()->after('approved_at');
            $table->string('filed_reference', 120)->nullable()->after('filed_at');

            $table->index(['tenant_id', 'status'], 'tax_declarations_tenant_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->dropIndex('tax_declarations_tenant_status_index');
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['checksum', 'approved_at', 'filed_at', 'filed_reference']);
        });

        Schema::table('tax_declarations', function (Blueprint $table): void {
            $table->renameColumn('supersedes_id', 'previous_declaration_id');
        });
    }
};
