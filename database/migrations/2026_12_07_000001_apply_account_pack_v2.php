<?php

use App\Models\Account;
use App\Models\Store;
use App\Services\Accounting\AccountPackV2UpgradeService;
use Database\Seeders\AccountPackSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accounts') || ! Schema::hasTable('stores')) {
            return;
        }

        $upgrade = app(AccountPackV2UpgradeService::class);

        Store::query()->orderBy('id')->each(function (Store $store) use ($upgrade): void {
            if (! Account::query()
                ->where('store_id', $store->id)
                ->where('code', '1100')
                ->exists()) {
                return;
            }

            $upgrade->upgrade($store);
        });

        if (Schema::hasTable('account_packs') && Schema::hasTable('account_mappings')) {
            $store = Store::query()->where('code', 'MAIN')->first();

            if ($store !== null
                && Account::query()
                    ->where('store_id', $store->id)
                    ->where('code', '1100')
                    ->exists()) {
                Artisan::call('db:seed', [
                    '--class' => AccountPackSeeder::class,
                    '--force' => true,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Additive data migration: do not remove accounts or mappings.
    }
};
