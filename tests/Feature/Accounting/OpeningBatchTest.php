<?php

use App\Enums\UserRole;
use App\Enums\ValuationMethod;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\InventoryBalance;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\OpeningBatch;
use App\Models\Product;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\OpeningBatchService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

function openingBatchContext(): array
{
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $fiscalYear = $store->fiscalYears()->where('is_current', true)->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager])->save();
    $capital = Account::query()->where('store_id', $store->id)->where('code', '3101')->firstOrFail();
    $cash = TreasuryAccount::query()->where('store_id', $store->id)->where('type', 'cash')->firstOrFail();
    $product = Product::query()->create([
        'code' => 'BATCH-PRODUCT',
        'name' => 'کالای افتتاحیه واحدی',
        'purchase_price' => 100,
        'sale_price' => 200,
        'item_type' => 'stock',
        'is_active' => true,
    ]);

    return compact('store', 'branch', 'warehouse', 'fiscalYear', 'manager', 'capital', 'cash', 'product');
}

it('posts a unified treasury and gl opening batch', function () {
    $context = openingBatchContext();

    $batch = app(OpeningBatchService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['type' => 'treasury', 'treasury_account_id' => $context['cash']->id, 'debit' => '1000', 'credit' => '0'],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '1000'],
        ],
        $context['manager'],
        'batch-treasury-1',
    );

    expect($batch->status)->toBe('posted')
        ->and($batch->journalEntry)->not->toBeNull()
        ->and($batch->journalEntry->totalDebit())->toBe('1000.00')
        ->and($batch->journalEntry->totalCredit())->toBe('1000.00')
        ->and($batch->lines()->count())->toBe(2);
});

it('posts an inventory line and creates its movement', function () {
    $context = openingBatchContext();

    $batch = app(OpeningBatchService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            [
                'type' => 'inventory',
                'warehouse_id' => $context['warehouse']->id,
                'product_id' => $context['product']->id,
                'quantity' => '2',
                'unit_cost' => '100',
            ],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '200'],
        ],
        $context['manager'],
        'batch-inventory-1',
    );

    expect(InventoryMovement::query()
        ->where('source_type', $batch->getMorphClass())
        ->where('source_id', $batch->id)
        ->sum('total_cost'))->toBe(200);
});

it('is idempotent for the same opening request', function () {
    $context = openingBatchContext();
    $service = app(OpeningBatchService::class);
    $payload = [
        ['type' => 'treasury', 'treasury_account_id' => $context['cash']->id, 'debit' => '500', 'credit' => '0'],
        ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '500'],
    ];

    $first = $service->post($context['store'], $context['branch'], $context['fiscalYear'], $context['fiscalYear']->starts_on->toDateString(), $payload, $context['manager'], 'batch-idem');
    $second = $service->post($context['store'], $context['branch'], $context['fiscalYear'], $context['fiscalYear']->starts_on->toDateString(), $payload, $context['manager'], 'batch-idem');

    expect($second->id)->toBe($first->id)
        ->and(OpeningBatch::query()->count())->toBe(1);
});

it('renders the unified opening page', function () {
    $context = openingBatchContext();

    $this->actingAs($context['manager'])
        ->get(route('opening-batches.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('opening-batches/Index')
            ->has('accounts')
            ->has('treasury_accounts')
            ->has('warehouses'));
});

it('creates a unified opening batch from the page request', function () {
    $context = openingBatchContext();

    $this->actingAs($context['manager'])
        ->post(route('opening-batches.store'), [
            'submission_token' => (string) Str::uuid(),
            'opening_date' => $context['fiscalYear']->starts_on->toDateString(),
            'notes' => 'افتتاحیه آزمایشی',
            'lines' => [
                ['type' => 'treasury', 'treasury_account_id' => $context['cash']->id, 'debit' => '700', 'credit' => '0'],
                ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '700'],
            ],
        ])
        ->assertRedirect(route('opening-batches.index'))
        ->assertSessionHasNoErrors();

    expect(OpeningBatch::query()->where('status', 'posted')->count())->toBe(1);
});

it('reconciles and reverses an inventory opening batch', function () {
    $context = openingBatchContext();
    $service = app(OpeningBatchService::class);

    $batch = $service->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            [
                'type' => 'inventory',
                'warehouse_id' => $context['warehouse']->id,
                'product_id' => $context['product']->id,
                'quantity' => '3',
                'unit_cost' => '100',
            ],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '300'],
        ],
        $context['manager'],
        'batch-reverse-1',
    );

    $reconciliation = $service->reconciliation($batch);

    expect($reconciliation['difference'])->toBe('0.00')
        ->and($reconciliation['inventory_difference'])->toBe('0.00');

    $reversed = $service->reverse($batch, $context['manager']);

    expect($reversed->status)->toBe('reversed')
        ->and($reversed->reversal_entry_id)->not->toBeNull();
});

it('posts a branch inception batch', function () {
    $context = openingBatchContext();
    $branch = Branch::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'INCEPTION-BRANCH',
        'name' => 'شعبهٔ جدید',
        'is_active' => true,
        'activated_on' => $context['fiscalYear']->starts_on->toDateString(),
    ]);

    $batch = app(OpeningBatchService::class)->post(
        $context['store'],
        $branch,
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['type' => 'gl', 'account_id' => $context['cash']->gl_account_id, 'debit' => '400', 'credit' => '0'],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '400'],
        ],
        $context['manager'],
        'branch-inception-1',
        null,
        'branch_inception',
    );

    expect($batch->status)->toBe('posted')
        ->and($batch->opening_scope)->toBe('branch_inception');
});

it('posts a warehouse inception batch', function () {
    $context = openingBatchContext();
    $warehouse = Warehouse::query()->create([
        'store_id' => $context['store']->id,
        'branch_id' => $context['branch']->id,
        'code' => 'INCEPTION-WH',
        'name' => 'انبار جدید',
        'is_active' => true,
        'activated_on' => $context['fiscalYear']->starts_on->toDateString(),
    ]);

    $batch = app(OpeningBatchService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            [
                'type' => 'inventory',
                'warehouse_id' => $warehouse->id,
                'product_id' => $context['product']->id,
                'quantity' => '1',
                'unit_cost' => '100',
            ],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '100'],
        ],
        $context['manager'],
        'warehouse-inception-1',
        null,
        'warehouse_inception',
    );

    expect($batch->status)->toBe('posted')
        ->and($batch->opening_scope)->toBe('warehouse_inception');
});

it('rejects posting inventory or treasury balances through a GL opening line', function () {
    $context = openingBatchContext();
    $inventory = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1104')
        ->firstOrFail();

    expect(fn () => app(OpeningBatchService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['type' => 'gl', 'account_id' => $inventory->id, 'debit' => '100', 'credit' => '0'],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '100'],
        ],
        $context['manager'],
        'batch-gl-inventory-bypass',
    ))->toThrow(DomainException::class);
});

it('audits unified opening posts', function () {
    $context = openingBatchContext();

    $batch = app(OpeningBatchService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['type' => 'treasury', 'treasury_account_id' => $context['cash']->id, 'debit' => '1000', 'credit' => '0'],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '1000'],
        ],
        $context['manager'],
        'batch-audit-1',
    );

    expect(AuditLog::query()
        ->where('auditable_type', $batch->getMorphClass())
        ->where('auditable_id', $batch->id)
        ->where('event', 'opening_batch_posted')
        ->exists())->toBeTrue();
});

it('enforces one opening batch per logical scope', function () {
    $context = openingBatchContext();

    $batch = app(OpeningBatchService::class)->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            ['type' => 'treasury', 'treasury_account_id' => $context['cash']->id, 'debit' => '1000', 'credit' => '0'],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '1000'],
        ],
        $context['manager'],
        'batch-scope-unique-1',
    );

    expect(fn () => OpeningBatch::query()->create([
        'store_id' => $batch->store_id,
        'branch_id' => $batch->branch_id,
        'fiscal_year_id' => $batch->fiscal_year_id,
        'opening_scope' => $batch->opening_scope,
        'scope_key' => $batch->scope_key,
        'opening_date' => $batch->opening_date,
        'status' => 'draft',
        'idempotency_key' => 'batch-scope-unique-2',
        'request_hash' => str_repeat('a', 64),
        'created_by' => $context['manager']->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('reverses duplicate inventory opening lines against their own fifo layers', function () {
    $context = openingBatchContext();
    $context['branch']->update(['valuation_method' => ValuationMethod::Fifo]);
    $service = app(OpeningBatchService::class);
    $batch = $service->post(
        $context['store'],
        $context['branch'],
        $context['fiscalYear'],
        $context['fiscalYear']->starts_on->toDateString(),
        [
            [
                'type' => 'inventory',
                'warehouse_id' => $context['warehouse']->id,
                'product_id' => $context['product']->id,
                'quantity' => '2',
                'unit_cost' => '100',
            ],
            [
                'type' => 'inventory',
                'warehouse_id' => $context['warehouse']->id,
                'product_id' => $context['product']->id,
                'quantity' => '3',
                'unit_cost' => '200',
            ],
            ['type' => 'gl', 'account_id' => $context['capital']->id, 'debit' => '0', 'credit' => '800'],
        ],
        $context['manager'],
        'batch-reverse-duplicate-lines',
    );

    $service->reverse($batch, $context['manager']);

    $balance = InventoryBalance::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['product']->id)
        ->firstOrFail();
    $layers = InventoryCostLayer::query()
        ->where('warehouse_id', $context['warehouse']->id)
        ->where('product_id', $context['product']->id)
        ->get();

    expect($layers)->toHaveCount(2)
        ->and($layers->every(fn (InventoryCostLayer $layer): bool => $layer->status === 'exhausted'))->toBeTrue()
        ->and($balance->quantity)->toBe('0.000')
        ->and($balance->inventory_value)->toBe('0.00');
});
