<?php

use App\Enums\InventoryMovementType;
use App\Enums\TreasuryAccountType;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Branches\BranchManagementService;
use App\Services\Inventory\InventoryService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{
 *     store: Store, branch: Branch, warehouse: Warehouse, fiscal_year: FiscalYear,
 *     manager: User, cash: TreasuryAccount, bank: TreasuryAccount, card: TreasuryAccount,
 *     cash_gl: Account
 * }
 */
function branchSettingsContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $accounts = TreasuryAccount::query()
        ->where('branch_id', $branch->id)
        ->where('is_active', true)
        ->get();
    $cash = $accounts->firstWhere('type', TreasuryAccountType::Cash);
    $bank = $accounts->firstWhere('type', TreasuryAccountType::Bank);
    $card = $accounts->firstWhere('type', TreasuryAccountType::Card);
    $cashGl = Account::query()
        ->where('store_id', $store->id)
        ->where('code', '1101')
        ->firstOrFail();

    return [
        'store' => $store,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'fiscal_year' => $fiscalYear,
        'manager' => $manager,
        'cash' => $cash,
        'bank' => $bank,
        'card' => $card,
        'cash_gl' => $cashGl,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function branchSettingsPayload(array $overrides = []): array
{
    return array_replace([
        'valuation_method' => 'moving_average',
        'allow_negative_cash' => true,
        'allow_negative_bank' => false,
        'default_cash_account_id' => null,
        'default_bank_account_id' => null,
        'default_card_account_id' => null,
        'invoice_print_format' => 'thermal_80',
        'thermal_copies' => 1,
        'invoice_header_note' => null,
    ], $overrides);
}

it('shows branch valuation, treasury, warehouse, numbering, and print settings', function () {
    $context = branchSettingsContext();

    $this->actingAs($context['manager'])
        ->get(route('branches.settings.edit', $context['branch']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branches/Settings')
            ->where('branch.id', $context['branch']->id)
            ->where('branch.valuation_method', 'moving_average')
            ->where('branch.valuation_locked', false)
            ->where('treasury.defaults.cash', $context['cash']->id)
            ->where('treasury.defaults.bank', $context['bank']->id)
            ->where('treasury.defaults.card', $context['card']->id)
            ->has('warehouses', 1)
            ->has('numbering.sequences')
            ->where('print.format', 'thermal_80'));
});

it('forbids users without branch management permission from opening settings', function () {
    $context = branchSettingsContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('branches.settings.edit', $context['branch']))
        ->assertForbidden();
});

it('updates valuation, treasury policies, defaults, and print settings', function () {
    $context = branchSettingsContext();
    $secondCash = TreasuryAccount::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'gl_account_id' => $context['cash_gl']->id,
        'code' => 'CASH-2',
        'name' => 'صندوق دوم',
        'type' => TreasuryAccountType::Cash,
        'is_default' => false,
        'is_active' => true,
    ]);

    $this->actingAs($context['manager'])
        ->patch(route('branches.settings.update', $context['branch']), branchSettingsPayload([
            'valuation_method' => 'fifo',
            'allow_negative_cash' => false,
            'allow_negative_bank' => true,
            'default_cash_account_id' => $secondCash->id,
            'default_bank_account_id' => $context['bank']->id,
            'default_card_account_id' => $context['card']->id,
            'invoice_print_format' => 'a5',
            'thermal_copies' => 2,
            'invoice_header_note' => 'سربرگ شعبه',
        ]))
        ->assertRedirect(route('branches.settings.edit', $context['branch']))
        ->assertSessionHasNoErrors();

    expect($context['branch']->refresh()->valuation_method->value)->toBe('fifo')
        ->and($context['branch']->allow_negative_cash)->toBeFalse()
        ->and($context['branch']->allow_negative_bank)->toBeTrue()
        ->and($secondCash->refresh()->is_default)->toBeTrue()
        ->and($context['cash']->refresh()->is_default)->toBeFalse()
        ->and($context['branch']->invoice_print_format)->toBe('a5')
        ->and($context['branch']->thermal_copies)->toBe(2)
        ->and($context['branch']->invoice_header_note)->toBe('سربرگ شعبه');
});

it('locks valuation after the branch has inventory movements', function () {
    $context = branchSettingsContext();

    $this->actingAs($context['manager'])
        ->patch(route('branches.settings.update', $context['branch']), branchSettingsPayload([
            'valuation_method' => 'fifo',
        ]))
        ->assertSessionHasNoErrors();
    $product = Product::query()->create([
        'code' => 'BRANCH-VALUATION-P',
        'name' => 'کالای قفل ارزش‌گذاری',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['warehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: $context['fiscal_year']->starts_on->toDateString(),
        idempotencyKey: 'branch-settings-valuation-lock',
        movementType: InventoryMovementType::Opening,
    );

    $this->actingAs($context['manager'])
        ->patch(route('branches.settings.update', $context['branch']), branchSettingsPayload([
            'valuation_method' => 'moving_average',
        ]))
        ->assertSessionHasErrors('branch');

    expect($context['branch']->refresh()->valuation_method->value)->toBe('fifo');
});

it('rejects a default treasury account from another branch', function () {
    $context = branchSettingsContext();
    $otherBranch = app(BranchManagementService::class)->create($context['store'], [
        'code' => 'BRANCH-SETTINGS-OTHER',
        'name' => 'شعبه دیگر تنظیمات',
        'phone' => null,
        'address' => null,
        'allow_presale' => false,
        'default_supplier_id' => null,
        'activated_on' => null,
    ]);
    $otherCash = TreasuryAccount::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $otherBranch->id,
        'gl_account_id' => $context['cash_gl']->id,
        'code' => 'CASH-OTHER',
        'name' => 'صندوق شعبه دیگر',
        'type' => TreasuryAccountType::Cash,
        'is_default' => true,
        'is_active' => false,
    ]);

    $this->actingAs($context['manager'])
        ->patch(route('branches.settings.update', $context['branch']), branchSettingsPayload([
            'default_cash_account_id' => $otherCash->id,
        ]))
        ->assertSessionHasErrors('default_cash_account_id');

    expect($context['cash']->refresh()->is_default)->toBeTrue();
});
