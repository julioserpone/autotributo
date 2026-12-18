<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F5-09c · Reglas explícitas de naturaleza IVA definidas por el contador.
 *
 * Una regla del tenant asigna una naturaleza a las líneas cuyo código
 * principal (o descripción normalizada exacta) coincide, según la dirección
 * comercial. No es una inferencia del código de tarifa: solo nace de una
 * acción humana con permiso de administración de reglas y cada línea aplicada
 * conserva su origen (`iva_nature_source`) y la regla que la determinó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iva_nature_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('direction', 16);
            $table->string('match_type', 24);
            $table->string('pattern', 255);
            $table->string('iva_nature', 40);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(
                ['tenant_id', 'direction', 'match_type', 'pattern'],
                'iva_nature_rules_identity_unique',
            );
            $table->index(['tenant_id', 'direction', 'is_active']);
        });

        Schema::table('fiscal_document_items', function (Blueprint $table): void {
            $table->string('iva_nature_source', 16)->nullable()->after('iva_nature_status');
            $table->foreignId('iva_nature_rule_id')
                ->nullable()
                ->after('iva_nature_source')
                ->constrained('iva_nature_rules')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_document_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('iva_nature_rule_id');
            $table->dropColumn('iva_nature_source');
        });

        Schema::dropIfExists('iva_nature_rules');
    }
};
