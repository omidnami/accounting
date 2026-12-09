<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('lifecycle_status', 20)
                ->default('active')
                ->after('is_active');
        });

        DB::table('branches')
            ->where('is_active', true)
            ->update(['lifecycle_status' => 'active']);
        DB::table('branches')
            ->where('is_active', false)
            ->update(['lifecycle_status' => 'inactive']);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn('lifecycle_status');
        });
    }
};
