<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retention_rates', function (Blueprint $table): void {
            $table->string('label', 500)->change();
            $table->text('rate_expression')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('retention_rates', function (Blueprint $table): void {
            $table->string('label', 200)->change();
            $table->string('rate_expression', 200)->nullable()->change();
        });
    }
};
