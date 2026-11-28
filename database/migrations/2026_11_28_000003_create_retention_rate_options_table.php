<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarifas por caso de un mismo código de retención.
 *
 * La contadora confirmó que los porcentajes con varias opciones («25 o 37»,
 * «3, 5, 8, 10, 15, 25, 37», «0 al 37») **dependen del caso**: convenio de
 * doble tributación, tipo de pago o tipo de beneficiario. El catálogo guarda
 * las opciones y su condición; elegir una es responsabilidad de F5-09.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retention_rate_options', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('retention_rate_id')->constrained('retention_rates')->cascadeOnDelete();
            $table->decimal('rate', 9, 6)->nullable();
            $table->string('condition_key', 32)->nullable();
            $table->string('condition_label', 160)->nullable();
            $table->string('legal_basis', 512)->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->timestampsTz();

            $table->index(['retention_rate_id', 'display_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retention_rate_options');
    }
};
