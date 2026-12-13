<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\Store;
use App\Models\StoreAccountPack;
use App\Services\Accounting\AccountPackProvisioningService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;

it('provisions the canonical pack for every store independently of live accounts', function () {
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    $main = Store::query()->where('code', 'MAIN')->firstOrFail();
    $second = Store::query()->create([
        'code' => 'SECOND',
        'name' => 'فروشگاه دوم',
        'currency' => 'IRR',
        'base_currency_id' => $main->base_currency_id,
        'timezone' => 'Asia/Tehran',
        'is_active' => true,
    ]);
    $assetClass = Account::query()
        ->where('store_id', $main->id)
        ->where('code', '1200')
        ->firstOrFail();
    Account::query()->create([
        'store_id' => $main->id,
        'parent_id' => $assetClass->id,
        'code' => '1199',
        'name' => 'حساب سفارشی خارج از بسته',
        'type' => 'asset',
        'level' => 'subsidiary',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
    $service = app(AccountPackProvisioningService::class);
    $pack = $service->pack();
    $result = $service->provision($second);
    $secondRun = $service->provision($second);
    $storePack = StoreAccountPack::query()
        ->where('store_id', $second->id)
        ->where('account_pack_id', $pack->id)
        ->firstOrFail();

    expect($pack->items()->count())->toBe(51)
        ->and($pack->items()->where('code', '1199')->exists())->toBeFalse()
        ->and(Account::query()->where('store_id', $second->id)->count())->toBe(51)
        ->and(Account::query()->where('store_id', $second->id)->where('code', '1109')->exists())->toBeTrue()
        ->and(AccountMapping::query()->where('store_id', $second->id)->count())
        ->toBe(count((array) config('accounting.default_accounts')))
        ->and($storePack->is_active)->toBeTrue()
        ->and($result['accounts_created'])->toBe(51)
        ->and($result['mappings_created'])->toBe(count((array) config('accounting.default_accounts')))
        ->and($secondRun['accounts_created'])->toBe(0)
        ->and($secondRun['mappings_created'])->toBe(0);
});

it('syncs the canonical account pack through the console command', function () {
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $this->artisan('accounting:account-pack:sync', ['--store' => 'MAIN'])
        ->assertExitCode(0);

    expect(AccountPack::query()->where('code', 'BASE_IR')->where('version', '2.0.0')->exists())->toBeTrue();
});
