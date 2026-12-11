<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'allow_negative_cash')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->boolean('allow_negative_cash')
                    ->default(false)
                    ->after('allow_presale');
            });
        }

        if (! Schema::hasColumn('branches', 'allow_negative_bank')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->boolean('allow_negative_bank')
                    ->default(false)
                    ->after('allow_negative_cash');
            });
        }

        // Preserve the historical behaviour of already-operating branches.
        // New branches created after this migration start with both policies off.
        DB::table('branches')->update([
            'allow_negative_cash' => true,
            'allow_negative_bank' => true,
        ]);
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropColumn(['allow_negative_cash', 'allow_negative_bank']);
        });
    }
};
