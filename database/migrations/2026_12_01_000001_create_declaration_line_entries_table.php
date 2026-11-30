<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('declaration_line_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('tax_declaration_id')->constrained('tax_declarations')->cascadeOnDelete();
            $table->string('line_code', 8);
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->bigInteger('amount_cents')->default(0);
            $table->timestampsTz();

            $table->index(['tenant_id', 'tax_declaration_id']);
            $table->index(['tenant_id', 'source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('declaration_line_entries');
    }
};
