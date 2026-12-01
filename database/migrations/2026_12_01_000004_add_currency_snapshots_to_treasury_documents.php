<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['receipts', 'payments', 'checks'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('currency_id')
                    ->nullable()
                    ->constrained('currencies')
                    ->restrictOnDelete();
                $table->decimal('exchange_rate_snapshot', 28, 8)->default(1);
                $table->decimal('original_amount', 24, 4)->nullable();
                $table->decimal('base_amount', 24, 2)->nullable();
            });
        }

        $baseCurrencies = DB::table('stores')->pluck('base_currency_id', 'id');

        foreach ($baseCurrencies as $storeId => $currencyId) {
            foreach (['receipts', 'payments', 'checks'] as $tableName) {
                DB::table($tableName)
                    ->where('store_id', $storeId)
                    ->update([
                        'currency_id' => $currencyId,
                        'exchange_rate_snapshot' => 1,
                        'original_amount' => DB::raw('amount'),
                        'base_amount' => DB::raw('amount'),
                    ]);
            }
        }
    }

    public function down(): void
    {
        foreach (['checks', 'payments', 'receipts'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('currency_id');
                $table->dropColumn(['exchange_rate_snapshot', 'original_amount', 'base_amount']);
            });
        }
    }
};
