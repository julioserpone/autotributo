<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Declaraciones tributarias versionadas (F5-02).
 *
 * El 104 deja de ser un borrador efímero: cada generación guarda una foto de
 * los casilleros calculados (`payload`) con su versión. Un borrador se puede
 * regenerar en el mismo registro; cuando exista una versión cerrada, la nueva
 * generación crea otra versión y enlaza la anterior (`previous_declaration_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_declarations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('form_code', 8);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('status', 16)->default('draft');
            $table->jsonb('payload');
            $table->foreignId('previous_declaration_id')
                ->nullable()
                ->constrained('tax_declarations')
                ->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('locked_at')->nullable();
            $table->timestampsTz();

            $table->unique(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'version'],
                'tax_declarations_version_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month'],
                'tax_declarations_period_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_declarations');
    }
};
