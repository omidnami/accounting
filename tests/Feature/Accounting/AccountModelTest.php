<?php

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\Store;

function createAccountStore(): Store
{
    return Store::query()->create([
        'code' => 'ACCOUNT-TEST',
        'name' => 'فروشگاه تست حساب',
    ]);
}

function createAccountGroup(Store $store): Account
{
    return Account::query()->create([
        'store_id' => $store->id,
        'code' => '1000',
        'name' => 'دارایی‌ها',
        'type' => AccountType::Asset,
        'level' => AccountLevel::General,
        'normal_balance' => NormalBalance::Debit,
    ]);
}

function createAccountClass(Store $store, Account $group): Account
{
    return Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $group->id,
        'code' => '1100',
        'name' => 'دارایی جاری',
        'type' => AccountType::Asset,
        'level' => AccountLevel::ClassLevel,
        'normal_balance' => NormalBalance::Debit,
    ]);
}

it('connects group, class and subsidiary accounts', function () {
    $store = createAccountStore();
    $general = createAccountGroup($store);
    $class = createAccountClass($store, $general);

    $cash = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $class->id,
        'code' => '1101',
        'name' => 'صندوق',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
    ]);

    expect($cash->parent->is($class))->toBeTrue()
        ->and($class->parent->is($general))->toBeTrue()
        ->and($class->children)->toHaveCount(1)
        ->and($cash->isSubsidiary())->toBeTrue()
        ->and($class->isClass())->toBeTrue()
        ->and($general->isGeneral())->toBeTrue();
});

it('rejects a subsidiary account without a class parent', function () {
    $store = createAccountStore();

    Account::query()->create([
        'store_id' => $store->id,
        'code' => '1101',
        'name' => 'صندوق بدون والد',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
    ]);
})->throws(DomainException::class);

it('rejects a class account without a group parent', function () {
    $store = createAccountStore();

    Account::query()->create([
        'store_id' => $store->id,
        'code' => '1100',
        'name' => 'کل بدون گروه',
        'type' => AccountType::Asset,
        'level' => AccountLevel::ClassLevel,
        'normal_balance' => NormalBalance::Debit,
    ]);
})->throws(DomainException::class);

it('rejects an account hierarchy with mismatched account types', function () {
    $store = createAccountStore();
    $liabilities = Account::query()->create([
        'store_id' => $store->id,
        'code' => '2000',
        'name' => 'بدهی‌ها',
        'type' => AccountType::Liability,
        'level' => AccountLevel::General,
        'normal_balance' => NormalBalance::Credit,
    ]);
    $liabilityClass = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $liabilities->id,
        'code' => '2100',
        'name' => 'بدهی جاری',
        'type' => AccountType::Liability,
        'level' => AccountLevel::ClassLevel,
        'normal_balance' => NormalBalance::Credit,
    ]);

    Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $liabilityClass->id,
        'code' => '1101',
        'name' => 'صندوق',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
    ]);
})->throws(DomainException::class);

it('prevents deleting an account that has children', function () {
    $store = createAccountStore();
    $general = createAccountGroup($store);
    createAccountClass($store, $general);

    $general->delete();
})->throws(DomainException::class);

it('rejects linking a subsidiary account to another store', function () {
    $firstStore = createAccountStore();
    $secondStore = Store::query()->create([
        'code' => 'ACCOUNT-TEST-2',
        'name' => 'فروشگاه دوم',
    ]);
    $general = createAccountGroup($firstStore);
    $class = createAccountClass($firstStore, $general);

    Account::query()->create([
        'store_id' => $secondStore->id,
        'parent_id' => $class->id,
        'code' => '1101',
        'name' => 'صندوق',
        'type' => AccountType::Asset,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
    ]);
})->throws(DomainException::class);
