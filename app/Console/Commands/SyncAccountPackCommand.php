<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Models\User;
use App\Services\Accounting\AccountPackProvisioningService;
use Illuminate\Console\Command;

class SyncAccountPackCommand extends Command
{
    protected $signature = 'accounting:account-pack:sync
        {--store=all : Store code or all}
        {--user-id= : Manager user id for audit attribution}';

    protected $description = 'Provision the canonical BASE_IR pack for one or all stores';

    public function handle(AccountPackProvisioningService $provisioning): int
    {
        $storeOption = $this->option('store');
        $storeCode = is_string($storeOption) ? $storeOption : 'all';
        $userOption = $this->option('user-id');
        $actor = is_numeric($userOption)
            ? User::query()->find((int) $userOption)
            : null;
        $stores = $storeCode === 'all'
            ? Store::query()->orderBy('id')->get()
            : Store::query()->where('code', $storeCode)->get();

        if ($stores->isEmpty()) {
            $this->error('No matching store found.');

            return self::FAILURE;
        }

        $rows = $stores
            ->map(fn (Store $store): array => $provisioning->provision($store, $actor))
            ->values();

        $this->table(
            ['Store', 'Pack', 'Accounts created', 'Mappings created'],
            $rows->map(fn (array $row): array => [
                $row['store_id'],
                $row['pack'],
                $row['accounts_created'],
                $row['mappings_created'],
            ])->all(),
        );
        $this->info('Canonical account pack provisioned.');

        return self::SUCCESS;
    }
}
