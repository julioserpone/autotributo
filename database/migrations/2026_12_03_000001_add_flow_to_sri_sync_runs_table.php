<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sri_sync_runs', function (Blueprint $table): void {
            $table->string('flow', 16)->default('received')->after('document_types');
            $table->jsonb('issued_states')->nullable()->after('flow');
        });
    }

    public function down(): void
    {
        Schema::table('sri_sync_runs', function (Blueprint $table): void {
            $table->dropColumn(['flow', 'issued_states']);
        });
    }
};
