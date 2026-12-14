<?php

use App\Enums\InventoryMovementType;
use App\Enums\UserRole;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\Inventory\InventoryService;
use App\Services\Reporting\MigrationPreflightService;
use App\Services\Reporting\ReconciliationService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{store: Store, fiscal_year: FiscalYear, manager: User}
 */
function reconciliationContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();

    return compact('store', 'fiscalYear', 'manager');
}

it('reports healthy reconciliation checks for a clean seeded store', function () {
    $context = reconciliationContext();
    $report = app(ReconciliationService::class)->report(
        $context['store'],
        $context['fiscalYear']->starts_on->toDateString(),
    );

    expect($report['summary']['failed'])->toBe(0)
        ->and($report['summary']['healthy'])->toBeTrue()
        ->and(collect($report['checks'])->pluck('code')->all())->toContain(
            'gl_balance',
            'inventory_gl',
            'layer_parity',
            'goods_in_transit',
            'receivables_aging',
            'payables_aging',
            'vat',
            'account_mappings',
            'treasury_negative',
            'bank_reconciliation',
        );
});

it('detects inventory subledger value without matching general ledger', function () {
    $context = reconciliationContext();
    $branch = $context['store']->defaultBranch;
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $product = Product::query()->create([
        'code' => 'RECON-P-1',
        'name' => 'کالای مغایرت تطبیق',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'reconciliation-unlinked-movement',
        movementType: InventoryMovementType::Opening,
    );
    $report = app(ReconciliationService::class)->report(
        $context['store'],
        $context['fiscalYear']->starts_on->toDateString(),
    );
    $inventory = collect($report['checks'])->firstWhere('code', 'inventory_gl');

    expect($report['summary']['healthy'])->toBeFalse()
        ->and($inventory['status'])->toBe('failed')
        ->and($inventory['difference'])->toBe('-200.00');
});

it('renders the reconciliation page for financial roles only', function () {
    $this->withoutVite();
    $context = reconciliationContext();
    $accountant = User::factory()->create();
    $accountant->forceFill(['role' => UserRole::Accountant, 'email_verified_at' => now()])->save();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier, 'email_verified_at' => now()])->save();

    $this->actingAs($context['manager'])
        ->get(route('reports.reconciliation'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/Reconciliation')
            ->where('report.summary.healthy', true));

    $this->actingAs($accountant)
        ->get(route('reports.reconciliation'))
        ->assertOk();

    $this->actingAs($cashier)
        ->get(route('reports.reconciliation'))
        ->assertForbidden();
});

it('passes reconciliation and cutover preflight on a clean store', function () {
    $context = reconciliationContext();
    $date = $context['fiscalYear']->starts_on->toDateString();

    $this->artisan('accounting:reconcile', ['--as-of' => $date])->assertExitCode(0);
    $this->artisan('accounting:migration:preflight', ['--as-of' => $date])->assertExitCode(0);
});

it('blocks cutover preflight while a POS session is open', function () {
    $context = reconciliationContext();
    $branch = $context['store']->defaultBranch;
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $cash = TreasuryAccount::query()
        ->where('store_id', $context['store']->id)
        ->where('branch_id', $branch->id)
        ->where('type', 'cash')
        ->firstOrFail();
    $sessionId = DB::table('pos_sessions')->insertGetId([
        'store_id' => $context['store']->id,
        'branch_id' => $branch->id,
        'user_id' => $context['manager']->id,
        'warehouse_id' => $warehouse->id,
        'cash_account_id' => $cash->id,
        'opened_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $report = app(MigrationPreflightService::class)->report(
        $context['store'],
        $context['fiscalYear']->starts_on->toDateString(),
    );
    $issue = collect($report['issues'])->firstWhere('code', 'open_pos_session');

    expect($report['ready'])->toBeFalse()
        ->and($issue)->not->toBeNull()
        ->and($issue['entity_type'])->toBe('pos_session')
        ->and($issue['entity_id'])->toBe($sessionId)
        ->and($issue['reference'])->toBe('POS-SESSION-'.$sessionId);

    $this->artisan('accounting:migration:preflight', [
        '--as-of' => $context['fiscalYear']->starts_on->toDateString(),
    ])->assertExitCode(1);
});

it('renders the cutover readiness page for managers and exports JSON', function () {
    $this->withoutVite();
    $context = reconciliationContext();
    $accountant = User::factory()->create();
    $accountant->forceFill(['role' => UserRole::Accountant, 'email_verified_at' => now()])->save();

    $this->actingAs($context['manager'])
        ->get(route('cutover-readiness.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/CutoverReadiness')
            ->where('report.ready', true)
            ->where('report.counts.blockers', 0));

    $this->actingAs($context['manager'])
        ->get(route('cutover-readiness.export'))
        ->assertOk()
        ->assertHeader('content-type', 'application/json')
        ->assertHeader('content-disposition');

    $this->actingAs($accountant)
        ->get(route('cutover-readiness.index'))
        ->assertForbidden();
});
