<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('branches', 'valuation_locked_at')) {
            Schema::table('branches', function (Blueprint $table): void {
                $table->timestamp('valuation_locked_at')
                    ->nullable()
                    ->after('valuation_method');
                $table->timestamp('valuation_method_changed_at')
                    ->nullable()
                    ->after('valuation_locked_at');
                $table->foreignId('valuation_method_changed_by')
                    ->nullable()
                    ->after('valuation_method_changed_at')
                    ->constrained('users')
                    ->nullOnDelete();
                $table->foreignId('valuation_method_changed_fiscal_year_id')
                    ->nullable()
                    ->after('valuation_method_changed_by')
                    ->constrained('fiscal_years')
                    ->nullOnDelete();
                $table->string('valuation_method_change_reason', 500)
                    ->nullable()
                    ->after('valuation_method_changed_fiscal_year_id');
            });
        }

        DB::table('branches')
            ->select('id')
            ->orderBy('id')
            ->chunkById(200, function ($branches): void {
                foreach ($branches as $branch) {
                    $firstMovement = DB::table('inventory_movements')
                        ->where('branch_id', $branch->id)
                        ->min('movement_date');

                    if ($firstMovement !== null) {
                        DB::table('branches')
                            ->where('id', $branch->id)
                            ->whereNull('valuation_locked_at')
                            ->update([
                                'valuation_locked_at' => $firstMovement.' 00:00:00',
                            ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('valuation_method_changed_by');
            $table->dropConstrainedForeignId('valuation_method_changed_fiscal_year_id');
            $table->dropColumn([
                'valuation_locked_at',
                'valuation_method_changed_at',
                'valuation_method_change_reason',
            ]);
        });
    }
};
