<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\Store;
use App\Services\Accounting\AccountPackV2UpgradeService;
use Database\Seeders\AccountPackSeeder;
use Database\Seeders\AccountSeeder;

function packV2Store(): Store
{
    return Store::query()->where('code', 'MAIN')->firstOrFail();
}

it('adds the missing BASE_IR v2 accounts idempotently', function () {
    $this->seed(AccountSeeder::class);
    $store = packV2Store();
    $codes = ['1108', '1109', '2105', '3103', '3201', '4104', '4201', '4202', '4203', '5107', '5108', '5201', '5202', '5203'];

    $ids = Account::query()
        ->where('store_id', $store->id)
        ->whereIn('code', $codes)
        ->pluck('id');

    AccountMapping::query()
        ->where('store_id', $store->id)
        ->whereIn('account_id', $ids)
        ->delete();

    Account::query()
        ->where('store_id', $store->id)
        ->whereIn('code', $codes)
        ->delete();

    expect(Account::query()->where('store_id', $store->id)->count())->toBe(37);

    $service = app(AccountPackV2UpgradeService::class);
    $first = $service->upgrade($store);
    $second = $service->upgrade($store);

    expect($first['created'])->toBe($codes)
        ->and($second['created'])->toBe([])
        ->and(Account::query()->where('store_id', $store->id)->count())->toBe(51)
        ->and(Account::query()->where('store_id', $store->id)->where('code', '1108')->firstOrFail()->parent->code)->toBe('1100')
        ->and(Account::query()->where('store_id', $store->id)->where('code', '3201')->firstOrFail()->parent->code)->toBe('3200')
        ->and(Account::query()->where('store_id', $store->id)->where('code', '5203')->firstOrFail()->parent->code)->toBe('5200');
});

it('self-heals the account pack to 51 items and 38 mappings', function () {
    $this->seed(AccountSeeder::class);
    $store = packV2Store();
    $codes = ['1108', '1109', '2105', '3103', '3201', '4104', '4201', '4202', '4203', '5107', '5108', '5201', '5202', '5203'];

    $ids = Account::query()
        ->where('store_id', $store->id)
        ->whereIn('code', $codes)
        ->pluck('id');

    AccountMapping::query()
        ->where('store_id', $store->id)
        ->whereIn('account_id', $ids)
        ->delete();
    Account::query()
        ->where('store_id', $store->id)
        ->whereIn('code', $codes)
        ->delete();

    $this->seed(AccountPackSeeder::class);

    $pack = AccountPack::query()
        ->where('code', 'BASE_IR')
        ->where('version', '2.0.0')
        ->firstOrFail();

    expect($pack->items()->count())->toBe(51)
        ->and(AccountMapping::query()->where('store_id', $store->id)->count())->toBe(38)
        ->and(Account::query()->where('store_id', $store->id)->count())->toBe(51);
});

it('exposes the upgrade as an idempotent artisan command', function () {
    $this->seed(AccountSeeder::class);

    $this->artisan('accounting:upgrade-pack-v2')
        ->expectsOutputToContain('BASE_IR@2.0.0 accounts and pack are up to date.')
        ->assertSuccessful();

    $this->artisan('accounting:upgrade-pack-v2', ['--dry-run' => true])
        ->expectsOutputToContain('0 missing account(s)')
        ->assertSuccessful();
});

it('refreshes the pack manifest hash when the item set changes', function () {
    $this->seed(AccountSeeder::class);
    $store = packV2Store();
    $pack = AccountPack::query()
        ->where('code', 'BASE_IR')
        ->where('version', '2.0.0')
        ->firstOrFail();

    $pack->forceFill(['manifest_hash' => 'stale-hash'])->save();

    $this->seed(AccountPackSeeder::class);

    expect($pack->refresh()->manifest_hash)->not->toBe('stale-hash');
});
