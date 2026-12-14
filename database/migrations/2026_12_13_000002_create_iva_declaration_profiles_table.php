<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuestionario del paso 2 del Formulario 104 (F5-09b).
 *
 * El SRI pregunta por el perfil de la operación antes de mostrar el
 * formulario: si hubo comercio exterior o activos fijos, notas de crédito,
 * turismo, retenciones o materiales de construcción. Las respuestas habilitan
 * u ocultan bloques del formulario y algunas reglas de cálculo.
 *
 * Se guarda una fila por empresa y período (año + mes de inicio + tipo de
 * período). `answers` es el mapa pregunta → booleano; `confirmed_at` distingue
 * la respuesta derivada de comprobantes de la que confirmó el contador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iva_declaration_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('period_kind', 16)->default('monthly');
            $table->jsonb('answers');
            $table->string('source', 16)->default('derived');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampsTz();

            $table->unique(
                ['tenant_id', 'company_id', 'year', 'month', 'period_kind'],
                'iva_declaration_profiles_period_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'year', 'month', 'period_kind'],
                'iva_declaration_profiles_period_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iva_declaration_profiles');
    }
};
