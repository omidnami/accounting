<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('module_schema_migrations', function (Blueprint $table): void {
            $table->timestamp('rolled_back_at')->nullable()->after('applied_at');
        });
    }

    public function down(): void
    {
        Schema::table('module_schema_migrations', function (Blueprint $table): void {
            $table->dropColumn('rolled_back_at');
        });
    }
};
