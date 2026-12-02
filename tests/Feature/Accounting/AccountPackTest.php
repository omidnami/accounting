<?php

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\AccountPackItem;
use App\Models\Store;
use App\Models\StoreAccountPack;
use App\Services\Accounting\SettingService;
use Database\Seeders\AccountSeeder;

it('applies the base account pack and mappings', function () {
    $this->seed(AccountSeeder::class);

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $pack = AccountPack::query()->where('code', 'BASE_IR')->where('version', '2.0.0')->firstOrFail();

    $legacy = AccountPack::query()->where('code', 'BASE_IR')->where('version', '1.0.0')->firstOrFail();

    expect($pack->items()->count())->toBe(51)
        ->and($legacy->items()->count())->toBe(41)
        ->and($pack->manifest_hash)->not->toBeNull()
        ->and(StoreAccountPack::query()
            ->where('store_id', $store->id)
            ->where('account_pack_id', $pack->id)
            ->where('is_active', true)
            ->exists())->toBeTrue()
        ->and(AccountMapping::query()->where('store_id', $store->id)->count())
        ->toBe(count((array) config('accounting.default_accounts')));
});

it('resolves mappings from the database before the config fallback', function () {
    $this->seed(AccountSeeder::class);

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $class = Account::query()->where('store_id', $store->id)->where('code', '1100')->firstOrFail();
    $override = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $class->id,
        'code' => '1199',
        'name' => 'صندوق جایگزین',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);
    $mapping = AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->firstOrFail();
    $mapping->forceFill(['account_id' => $override->id])->save();

    $settings = app(SettingService::class);

    expect($settings->defaultAccountCode('cash', $store->id))->toBe('1199')
        ->and($settings->defaultAccountId('cash', $store->id))->toBe($override->id);
});

it('falls back to the config code when the database mapping is inactive', function () {
    $this->seed(AccountSeeder::class);

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->update(['is_active' => false]);

    $settings = app(SettingService::class);
    $configCode = (string) config('accounting.default_accounts.cash');

    expect($settings->defaultAccountCode('cash', $store->id))->toBe($configCode);
});


it('does not overwrite customized mappings or pack items on reseed', function () {
    $this->seed(AccountSeeder::class);

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $class = Account::query()->where('store_id', $store->id)->where('code', '1100')->firstOrFail();
    $override = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $class->id,
        'code' => '1198',
        'name' => 'صندوق سفارشی',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);
    AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->update(['account_id' => $override->id]);
    AccountPackItem::query()
        ->whereHas('pack', fn ($query) => $query->where('code', 'BASE_IR')->where('version', '2.0.0'))
        ->where('code', '1101')
        ->update(['name' => 'نام سفارشی']);

    $this->seed(AccountSeeder::class);

    $mapping = AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->firstOrFail();
    $item = AccountPackItem::query()
        ->whereHas('pack', fn ($query) => $query->where('code', 'BASE_IR')->where('version', '2.0.0'))
        ->where('code', '1101')
        ->firstOrFail();

    expect($mapping->account_id)->toBe($override->id)
        ->and($item->name)->toBe('نام سفارشی');
});
