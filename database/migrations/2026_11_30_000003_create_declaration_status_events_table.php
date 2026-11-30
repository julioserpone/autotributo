<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * F5-05 · Historial del ciclo de vida.
 *
 * Registro append-only de cada transición de estado de una declaración, con
 * el motivo cuando aplica. Es la evidencia de quién aprobó o presentó qué y
 * cuándo, y de por qué se generó una versión nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('declaration_status_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('tax_declaration_id')->constrained('tax_declarations')->cascadeOnDelete();
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->nullable();

            $table->index(
                ['tax_declaration_id', 'created_at'],
                'declaration_status_events_declaration_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('declaration_status_events');
    }
};
