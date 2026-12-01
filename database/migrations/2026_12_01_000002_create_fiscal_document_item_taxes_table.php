<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_document_item_taxes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('fiscal_document_item_id')->constrained('fiscal_document_items')->cascadeOnDelete();
            $table->string('tax_code', 8);
            $table->string('sri_percentage_code', 4);
            $table->decimal('rate', 9, 6)->default(0);
            $table->bigInteger('base_cents')->default(0);
            $table->bigInteger('amount_cents')->default(0);
            $table->timestampsTz();
            $table->index(['tenant_id', 'fiscal_document_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_document_item_taxes');
    }
};
