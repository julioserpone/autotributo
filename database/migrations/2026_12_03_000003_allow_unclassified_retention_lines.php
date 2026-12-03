<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retention_lines', function (Blueprint $table): void {
            $table->string('retention_code', 8)->nullable()->change();
            $table->string('support_document_type', 8)->nullable();
            $table->date('support_document_date')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('retention_lines')->whereNull('retention_code')->exists()) {
            throw new RuntimeException('Asigne un código a las líneas de retención antes de revertir esta migración.');
        }

        Schema::table('retention_lines', function (Blueprint $table): void {
            $table->string('retention_code', 8)->nullable(false)->change();
            $table->dropColumn(['support_document_type', 'support_document_date']);
        });
    }
};
