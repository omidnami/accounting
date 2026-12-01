<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('currency_id')
                ->nullable()
                ->constrained('currencies')
                ->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 8)->default(1);
            $table->decimal('original_total', 24, 4)->nullable();
            $table->decimal('base_total', 24, 2)->nullable();
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->foreignId('currency_id')
                ->nullable()
                ->constrained('currencies')
                ->restrictOnDelete();
            $table->decimal('exchange_rate_snapshot', 28, 8)->default(1);
        });

        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->decimal('original_debit', 24, 4)->nullable();
            $table->decimal('original_credit', 24, 4)->nullable();
        });

        $baseCurrencies = DB::table('stores')->pluck('base_currency_id', 'id');

        foreach ($baseCurrencies as $storeId => $currencyId) {
            DB::table('invoices')
                ->where('store_id', $storeId)
                ->update([
                    'currency_id' => $currencyId,
                    'exchange_rate_snapshot' => 1,
                    'original_total' => DB::raw('total'),
                    'base_total' => DB::raw('total'),
                ]);

            DB::table('journal_entries')
                ->where('store_id', $storeId)
                ->update([
                    'currency_id' => $currencyId,
                    'exchange_rate_snapshot' => 1,
                ]);
        }

        DB::table('journal_entry_lines')->update([
            'original_debit' => DB::raw('debit'),
            'original_credit' => DB::raw('credit'),
        ]);
    }

    public function down(): void
    {
        Schema::table('journal_entry_lines', function (Blueprint $table) {
            $table->dropColumn(['original_debit', 'original_credit']);
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('currency_id');
            $table->dropColumn('exchange_rate_snapshot');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('currency_id');
            $table->dropColumn(['exchange_rate_snapshot', 'original_total', 'base_total']);
        });
    }
};
