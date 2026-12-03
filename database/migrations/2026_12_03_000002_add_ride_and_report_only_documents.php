<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->string('ride_path', 512)->nullable()->after('xml_size');
            $table->string('xml_path', 512)->nullable()->change();
            $table->char('xml_sha256', 64)->nullable()->change();
            $table->integer('xml_size')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table): void {
            $table->dropColumn('ride_path');
            $table->string('xml_path', 512)->nullable(false)->change();
            $table->char('xml_sha256', 64)->nullable(false)->change();
            $table->integer('xml_size')->nullable(false)->change();
        });
    }
};
