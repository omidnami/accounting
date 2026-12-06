<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_sequences', function (Blueprint $table): void {
            $table->string('pattern', 100)
                ->default('{prefix}{number}')
                ->after('prefix');
            $table->string('reset_policy', 20)
                ->default('fiscal_year')
                ->after('padding');
            $table->timestamp('last_allocated_at')->nullable()->after('is_active');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE document_sequences MODIFY document_type ENUM(
                    'journal_entry',
                    'sales_invoice',
                    'sales_return',
                    'purchase_invoice',
                    'purchase_return',
                    'quotation',
                    'receipt',
                    'payment',
                    'check',
                    'stock_count',
                    'inventory_transfer'
                ) NOT NULL",
            );
        }

        $this->backfillNewTypes();
    }

    public function down(): void
    {
        DB::table('document_sequences')
            ->whereIn('document_type', ['stock_count', 'inventory_transfer'])
            ->delete();

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE document_sequences MODIFY document_type ENUM(
                    'journal_entry',
                    'sales_invoice',
                    'sales_return',
                    'purchase_invoice',
                    'purchase_return',
                    'quotation',
                    'receipt',
                    'payment',
                    'check'
                ) NOT NULL",
            );
        }

        Schema::table('document_sequences', function (Blueprint $table): void {
            $table->dropColumn(['pattern', 'reset_policy', 'last_allocated_at']);
        });
    }

    private function backfillNewTypes(): void
    {
        $now = now();
        $types = [
            'stock_count' => 'STK-',
            'inventory_transfer' => 'TRF-',
        ];

        $years = DB::table('fiscal_years')->get(['id', 'store_id', 'title']);

        foreach ($years as $year) {
            $branches = DB::table('branches')
                ->where('store_id', $year->store_id)
                ->where('is_active', true)
                ->get(['id']);

            foreach ($branches as $branch) {
                foreach ($types as $type => $prefix) {
                    DB::table('document_sequences')->insertOrIgnore([
                        'store_id' => $year->store_id,
                        'branch_id' => $branch->id,
                        'fiscal_year_id' => $year->id,
                        'document_type' => $type,
                        'prefix' => $prefix.$year->title.'-',
                        'pattern' => '{prefix}{number}',
                        'next_number' => 1,
                        'padding' => 6,
                        'reset_policy' => 'fiscal_year',
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }
};
