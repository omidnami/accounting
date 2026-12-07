<?php

namespace Database\Seeders;

use App\Modules\ModuleCatalogSynchronizer;
use App\Modules\PermissionSynchronizer;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            CurrencySeeder::class,
            AccountSeeder::class,
            AccountingSetupSeeder::class,
        ]);

        app(ModuleCatalogSynchronizer::class)->sync();
        app(PermissionSynchronizer::class)->seedSystemRoles();
    }
}
