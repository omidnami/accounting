<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Currency;
use App\Models\Store;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StoreSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $currency = Currency::query()->firstOrCreate(
                ['code' => 'IRR'],
                [
                    'name' => 'ریال ایران',
                    'symbol' => '﷼',
                    'precision' => 2,
                    'is_active' => true,
                ],
            );

            $store = Store::query()->firstOrCreate(
                ['code' => 'MAIN'],
                [
                    'name' => 'فروشگاه اصلی',
                    'currency' => 'IRR',
                    'base_currency_id' => $currency->id,
                    'timezone' => 'Asia/Tehran',
                    'is_active' => true,
                ],
            );

            if ($store->base_currency_id === null) {
                $store->forceFill(['base_currency_id' => $currency->id])->save();
            }

            $branch = Branch::query()->firstOrCreate(
                [
                    'store_id' => $store->id,
                    'code' => 'MAIN',
                ],
                [
                    'name' => 'شعبه اصلی',
                    'is_default' => true,
                    'is_active' => true,
                    'allow_negative_cash' => true,
                    'allow_negative_bank' => true,
                ],
            );

            Warehouse::query()->firstOrCreate(
                [
                    'branch_id' => $branch->id,
                    'code' => 'MAIN',
                ],
                [
                    'store_id' => $store->id,
                    'name' => 'انبار اصلی',
                    'is_default' => true,
                    'is_active' => true,
                ],
            );
        });
    }
}
