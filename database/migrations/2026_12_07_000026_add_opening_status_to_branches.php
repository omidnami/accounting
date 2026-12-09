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
            $table->string('opening_status', 20)
                ->default('pending')
                ->after('lifecycle_status');
        });

        // Branches created before this contract already operate; treat their
        // opening as complete instead of blocking existing documents.
        DB::table('branches')->update(['opening_status' => 'posted']);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn('opening_status');
        });
    }
};
