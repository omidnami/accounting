<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_sequences')) {
            return;
        }

        Schema::table('document_sequences', function (Blueprint $table): void {
            $table->enum('document_type', [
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
                'inventory_transfer',
                'treasury_transfer',
            ])->change();
        });

        $this->backfillTreasuryTransferType();
    }

    public function down(): void
    {
        if (! Schema::hasTable('document_sequences')) {
            return;
        }

        DB::table('document_sequences')
            ->where('document_type', 'treasury_transfer')
            ->delete();

        Schema::table('document_sequences', function (Blueprint $table): void {
            $table->enum('document_type', [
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
                'inventory_transfer',
            ])->change();
        });
    }

    private function backfillTreasuryTransferType(): void
    {
        $now = now();

        $years = DB::table('fiscal_years')->get(['id', 'store_id', 'title']);

        foreach ($years as $year) {
            $branches = DB::table('branches')
                ->where('store_id', $year->store_id)
                ->where('is_active', true)
                ->get(['id']);

            foreach ($branches as $branch) {
                DB::table('document_sequences')->insertOrIgnore([
                    'store_id' => $year->store_id,
                    'branch_id' => $branch->id,
                    'fiscal_year_id' => $year->id,
                    'document_type' => 'treasury_transfer',
                    'prefix' => 'TT-'.$year->title.'-',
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
};
