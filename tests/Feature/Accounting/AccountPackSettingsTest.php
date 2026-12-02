<?php

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPackItem;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\AccountSeeder;
use Inertia\Testing\AssertableInertia as Assert;

function accountPackSettingsContext(): array
{
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();

    return compact('store', 'manager');
}

it('shows the active account pack and mappings', function () {
    ['manager' => $manager] = accountPackSettingsContext();

    $this->actingAs($manager)
        ->get(route('account-pack.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/AccountPack')
            ->where('pack.code', 'BASE_IR')
            ->where('pack.version', '2.0.0')
            ->where('pack.items_count', 51)
            ->has('mappings', 38)
            ->has('accounts')
            ->where('parity.counts.blocking_issues', 0)
            ->where('parity.can_apply', false));
});

it('updates a mapping and increments its version', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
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

    $this->actingAs($manager)
        ->patch(route('account-pack.update'), [
            'mappings' => ['cash' => $override->id],
        ])
        ->assertRedirect(route('account-pack.edit'))
        ->assertSessionHasNoErrors();

    $mapping = AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->firstOrFail();

    expect($mapping->account_id)->toBe($override->id)
        ->and($mapping->version)->toBe(2);
});

it('rejects a class account as a mapping target', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
    $class = Account::query()->where('store_id', $store->id)->where('code', '1100')->firstOrFail();

    $this->actingAs($manager)
        ->from(route('account-pack.edit'))
        ->patch(route('account-pack.update'), [
            'mappings' => ['cash' => $class->id],
        ])
        ->assertRedirect(route('account-pack.edit'))
        ->assertSessionHasErrors('mappings');
});

it('forbids non-managers from account pack settings', function () {
    accountPackSettingsContext();
    $accountant = User::factory()->create(['role' => UserRole::Accountant]);

    $this->actingAs($accountant)
        ->get(route('account-pack.edit'))
        ->assertForbidden();
});


it('detects and repairs a missing pack account', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
    AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'goods_in_transit')
        ->delete();
    Account::query()
        ->where('store_id', $store->id)
        ->where('code', '1109')
        ->firstOrFail()
        ->delete();

    $this->actingAs($manager)
        ->get(route('account-pack.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('parity.counts.missing_accounts', 1)
            ->where('parity.can_apply', true));

    $this->actingAs($manager)
        ->post(route('account-pack.apply'))
        ->assertRedirect(route('account-pack.edit'));

    expect(Account::query()->where('store_id', $store->id)->where('code', '1109')->exists())->toBeTrue();
});

it('detects and repairs a missing mapping', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
    AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->delete();

    $this->actingAs($manager)
        ->get(route('account-pack.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('parity.counts.missing_mappings', 1)
            ->where('parity.can_apply', true));

    $this->actingAs($manager)
        ->post(route('account-pack.apply'))
        ->assertRedirect(route('account-pack.edit'));

    $mapping = AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->firstOrFail();

    expect($mapping->account->code)->toBe('1101');
});

it('forbids non-managers from applying the account pack', function () {
    accountPackSettingsContext();
    $accountant = User::factory()->create(['role' => UserRole::Accountant]);

    $this->actingAs($accountant)
        ->post(route('account-pack.apply'))
        ->assertForbidden();
});


it('rejects a mapping target with the wrong account nature', function () {
    ['store' => $store, 'manager' => $manager] = accountPackSettingsContext();
    $class = Account::query()->where('store_id', $store->id)->where('code', '5100')->firstOrFail();
    $expense = Account::query()->create([
        'store_id' => $store->id,
        'parent_id' => $class->id,
        'code' => '5199',
        'name' => 'هزینه آزمایشی',
        'type' => AccountType::Expense,
        'level' => AccountLevel::Subsidiary,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
    ]);

    $this->actingAs($manager)
        ->from(route('account-pack.edit'))
        ->patch(route('account-pack.update'), [
            'mappings' => ['cash' => $expense->id],
        ])
        ->assertRedirect(route('account-pack.edit'))
        ->assertSessionHasErrors('mappings');

    expect(AccountMapping::query()
        ->where('store_id', $store->id)
        ->where('mapping_key', 'cash')
        ->firstOrFail()
        ->account->code)->toBe('1101');
});


it('blocks apply when the pack has a structural mismatch', function () {
    ['manager' => $manager] = accountPackSettingsContext();
    AccountPackItem::query()
        ->whereHas('pack', fn ($query) => $query->where('code', 'BASE_IR')->where('version', '2.0.0'))
        ->where('code', '1101')
        ->update(['type' => 'liability']);

    $this->actingAs($manager)
        ->from(route('account-pack.edit'))
        ->post(route('account-pack.apply'))
        ->assertRedirect(route('account-pack.edit'))
        ->assertSessionHasErrors('pack');
});
