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
                'expense',
                'other_income',
                'capital_contribution',
                'capital_withdrawal',
                'party_adjustment',
            ])->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('document_sequences')) {
            return;
        }

        DB::table('document_sequences')
            ->where('document_type', 'party_adjustment')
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
                'treasury_transfer',
                'expense',
                'other_income',
                'capital_contribution',
                'capital_withdrawal',
            ])->change();
        });
    }
};
