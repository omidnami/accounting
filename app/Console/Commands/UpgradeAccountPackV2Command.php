<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\Accounting\AccountPackV2UpgradeService;
use Database\Seeders\AccountPackSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class UpgradeAccountPackV2Command extends Command
{
    protected $signature = 'accounting:upgrade-pack-v2 {--dry-run : Report missing accounts without writing}';

    protected $description = 'Apply the additive BASE_IR@2.0.0 accounts and refresh the account pack.';

    public function handle(AccountPackV2UpgradeService $upgrade): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $stores = Store::query()->orderBy('id')->get();

        if ($dryRun) {
            foreach ($stores as $store) {
                $this->line(
                    "Store {$store->code}: ".count($upgrade->missingCodes($store)).' missing account(s)',
                );
            }

            return self::SUCCESS;
        }

        try {
            foreach ($stores as $store) {
                $result = $upgrade->upgrade($store);
                $this->line(sprintf(
                    'Store %s: %d created, %d existing',
                    $store->code,
                    count($result['created']),
                    count($result['existing']),
                ));
            }

            if (Store::query()->where('code', 'MAIN')->exists()) {
                Artisan::call('db:seed', [
                    '--class' => AccountPackSeeder::class,
                    '--force' => true,
                ]);
            }
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('BASE_IR@2.0.0 accounts and pack are up to date.');

        return self::SUCCESS;
    }
}
