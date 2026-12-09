<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valores confirmados por el contador para un casillero del 104.
 *
 * El borrador se calcula desde los comprobantes; este registro guarda la
 * cifra que el contador decide declarar cuando el dato automático no alcanza
 * (una clasificación que falta, un arrastre, una estimación). Cada override
 * exige motivo y autor, y se aplica sobre el casillero antes de persistir la
 * declaración. `deleted_at` conserva la traza de las correcciones retiradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form104_line_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('form_code', 8)->default('104');
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('line_code', 8);
            $table->bigInteger('value_cents');
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletesTz();
            $table->timestampsTz();

            $table->unique(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month', 'line_code'],
                'form104_line_overrides_unique',
            );
            $table->index(
                ['tenant_id', 'company_id', 'form_code', 'year', 'month'],
                'form104_line_overrides_period_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form104_line_overrides');
    }
};
