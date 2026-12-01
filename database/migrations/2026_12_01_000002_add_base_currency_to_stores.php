<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->foreignId('base_currency_id')
                ->nullable()
                ->after('currency')
                ->constrained('currencies')
                ->restrictOnDelete();
        });

        $stores = DB::table('stores')->select('id', 'currency')->get();
        $currencyIds = [];

        foreach ($stores as $store) {
            $code = strtoupper((string) $store->currency) ?: 'IRR';

            $currencyId = DB::table('currencies')->where('code', $code)->value('id');

            if (! $currencyId) {
                $currencyId = DB::table('currencies')->insertGetId([
                    'code' => $code,
                    'name' => $code,
                    'precision' => 2,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $currencyIds[$store->id] = $currencyId;
        }

        foreach ($currencyIds as $storeId => $currencyId) {
            DB::table('stores')->where('id', $storeId)->update([
                'base_currency_id' => $currencyId,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('base_currency_id');
        });
    }
};
