<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opening_batches', function (Blueprint $table): void {
            $table->string('scope_key', 120)->nullable()->after('opening_scope');
        });

        $seen = [];

        DB::table('opening_batches')
            ->orderBy('id')
            ->get(['id', 'store_id', 'branch_id', 'fiscal_year_id', 'opening_scope'])
            ->each(function (object $batch) use (&$seen): void {
                $scopeKey = match ($batch->opening_scope) {
                    'branch_inception' => 'branch_inception',
                    'warehouse_inception' => 'warehouse:'.(
                        DB::table('opening_balance_lines')
                            ->where('opening_batch_id', $batch->id)
                            ->where('line_type', 'inventory')
                            ->value('warehouse_id') ?? 0
                    ),
                    default => 'fiscal_year:'.$batch->fiscal_year_id,
                };

                $uniqueBase = $batch->store_id.'|'.$batch->branch_id.'|'.$scopeKey;

                if (isset($seen[$uniqueBase])) {
                    $scopeKey .= ':legacy:'.$batch->id;
                }

                $seen[$uniqueBase] = true;

                DB::table('opening_batches')
                    ->where('id', $batch->id)
                    ->update(['scope_key' => $scopeKey]);
            });

        Schema::table('opening_batches', function (Blueprint $table): void {
            $table->unique(
                ['store_id', 'branch_id', 'scope_key'],
                'opening_batches_scope_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('opening_batches', function (Blueprint $table): void {
            $table->dropUnique('opening_batches_scope_unique');
            $table->dropColumn('scope_key');
        });
    }
};
