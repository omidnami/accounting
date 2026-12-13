<?php

use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryStatus;
use App\Enums\ProductSerialStatus;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Branch;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\FiscalYear;
use App\Models\InventoryBalance;
use App\Models\InventoryCostLayer;
use App\Models\InventoryTransfer;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Branches\BranchContextService;
use App\Services\Branches\BranchManagementService;
use App\Services\Branches\BranchValuationService;
use App\Services\Branches\WarehouseService;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\InventoryTransferService;
use App\Services\Reporting\GoodsInTransitReportService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{
 *     store: Store, fiscal_year: FiscalYear, manager: User, source_branch: Branch,
 *     source_warehouse: Warehouse, destination_branch: Branch,
 *     destination_warehouse: Warehouse
 * }
 */
function crossBranchTransferContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $fiscalYear = FiscalYear::query()
        ->where('store_id', $store->id)
        ->where('is_current', true)
        ->firstOrFail();
    $sourceBranch = $store->defaultBranch;
    $sourceWarehouse = $sourceBranch->warehouses()->where('is_default', true)->firstOrFail();
    $destinationBranch = Branch::query()->create([
        'store_id' => $store->id,
        'code' => 'CROSS-DEST',
        'name' => 'شعبه مقصد انتقال',
        'is_default' => false,
        'is_active' => true,
    ]);
    $destinationWarehouse = Warehouse::query()->create([
        'store_id' => $store->id,
        'branch_id' => $destinationBranch->id,
        'code' => 'MAIN',
        'name' => 'انبار شعبه مقصد',
        'is_default' => true,
        'is_active' => true,
    ]);
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();

    return compact(
        'store',
        'fiscalYear',
        'manager',
        'sourceBranch',
        'sourceWarehouse',
        'destinationBranch',
        'destinationWarehouse',
    );
}

it('dispatches cross-branch inventory to goods in transit and receives it at destination', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-1',
        'name' => 'کالای انتقال بین شعب',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-opening-1',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '4']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $sourceBalance = InventoryBalance::query()
        ->where('warehouse_id', $context['sourceWarehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $transitAccount = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1109')
        ->firstOrFail();
    $transitBalance = JournalEntryLine::query()
        ->where('account_id', $transitAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('status', JournalEntryStatus::Posted)
            ->where('source_type', InventoryTransfer::class)
            ->where('source_id', $transfer->id))
        ->sum('debit');
    $branchType = DimensionType::query()
        ->whereNull('store_id')
        ->where('code', 'branch')
        ->firstOrFail();
    $branchValue = DimensionValue::query()
        ->where('dimension_type_id', $branchType->id)
        ->where('branch_id', $context['sourceBranch']->id)
        ->firstOrFail();
    $dispatchLine = JournalEntryLine::query()
        ->where('account_id', $transitAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query
            ->where('source_type', InventoryTransfer::class)
            ->where('source_id', $transfer->id))
        ->firstOrFail();

    $inTransitRows = app(InventoryTransferService::class)->paginate(
        $context['store'],
        ['status' => 'in_transit'],
        $context['destinationBranch']->id,
        false,
    )->items();

    expect($transfer->status)->toBe('in_transit')
        ->and($transfer->destination_branch_id)->toBe($context['destinationBranch']->id)
        ->and($transfer->source_journal_entry_id)->not->toBeNull()
        ->and($sourceBalance->quantity)->toBe('6.000')
        ->and((string) $transitBalance)->toBe('400')
        ->and($dispatchLine->dimensions()->where('dimension_value_id', $branchValue->id)->exists())->toBeTrue()
        ->and($inTransitRows)->toHaveCount(1)
        ->and($inTransitRows[0]['source_branch']['id'])->toBe($context['sourceBranch']->id)
        ->and($inTransitRows[0]['items'][0]['remaining_quantity'])->toBe('4.000')
        ->and(DB::table('audit_logs')
            ->where('event', 'inventory_transfer_dispatched')
            ->where('auditable_type', InventoryTransfer::class)
            ->where('auditable_id', $transfer->id)
            ->exists())->toBeTrue();

    $item = $transfer->items()->firstOrFail();
    $received = app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '4']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-receive-1',
    );
    $destinationBalance = InventoryBalance::query()
        ->where('warehouse_id', $context['destinationWarehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $transitNet = JournalEntryLine::query()
        ->where('account_id', $transitAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query->where('status', JournalEntryStatus::Posted))
        ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')
        ->value('net');
    $receipt = $received->receipts->firstOrFail();
    $receiptEntry = JournalEntry::query()->findOrFail($receipt->journal_entry_id);
    $receiptTransitLine = JournalEntryLine::query()
        ->where('journal_entry_id', $receiptEntry->id)
        ->where('account_id', $transitAccount->id)
        ->where('credit', '>', 0)
        ->firstOrFail();

    expect($received->status)->toBe('received')
        ->and($destinationBalance->quantity)->toBe('4.000')
        ->and($destinationBalance->inventory_value)->toBe('400.00')
        ->and((string) $transitNet)->toBe('0')
        ->and($received->receipts)->toHaveCount(1)
        ->and((int) $receiptEntry->branch_id)->toBe($context['destinationBranch']->id)
        ->and($receiptTransitLine->dimensions()
            ->where('dimension_value_id', $branchValue->id)
            ->exists())->toBeTrue()
        ->and(DB::table('audit_logs')
            ->where('event', 'inventory_transfer_received')
            ->where('auditable_type', $receipt->getMorphClass())
            ->where('auditable_id', $receipt->id)
            ->exists())->toBeTrue();

    $repeat = app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '4']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-receive-1',
    );

    expect($repeat->id)->toBe($transfer->id)
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['destinationWarehouse']->id)
            ->where('product_id', $product->id)
            ->value('quantity'))->toBe('4.000');
});

it('supports partial destination receipts and clears goods in transit gradually', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-2',
        'name' => 'کالای دریافت جزئی',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $inventory = app(InventoryService::class);
    $inventory->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-opening-2',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '5']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $item = $transfer->items()->firstOrFail();

    $partial = app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '2']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-partial-1',
    );

    $partialBlockers = app(BranchValuationService::class)
        ->status($context['sourceBranch'])['blockers'];
    $destinationBlockers = app(BranchValuationService::class)
        ->status($context['destinationBranch'])['blockers'];
    $transitAccountAfterPartial = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1109')
        ->firstOrFail();
    $transitAfterPartial = JournalEntryLine::query()
        ->where('account_id', $transitAccountAfterPartial->id)
        ->whereHas('journalEntry', fn ($query) => $query->where('status', JournalEntryStatus::Posted))
        ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')
        ->value('net');

    expect($partial->status)->toBe('partially_received')
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['destinationWarehouse']->id)
            ->where('product_id', $product->id)
            ->value('quantity'))->toBe('2.000')
        ->and((string) $transitAfterPartial)->toBe('300')
        ->and($partial->items()->firstOrFail()->remainingCost())->toBe('300.00')
        ->and($partialBlockers)->toContain('کالای در راه مربوط به شعبه وجود دارد.')
        ->and($destinationBlockers)->toContain('کالای در راه مربوط به شعبه وجود دارد.');

    expect(fn () => app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '4']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-partial-over',
    ))->toThrow(DomainException::class);

    $complete = app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '3']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-partial-2',
    );
    $transitAccount = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1109')
        ->firstOrFail();
    $transitNet = JournalEntryLine::query()
        ->where('account_id', $transitAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query->where('status', JournalEntryStatus::Posted))
        ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')
        ->value('net');

    $completeBlockers = app(BranchValuationService::class)
        ->status($context['sourceBranch'])['blockers'];

    expect($complete->status)->toBe('received')
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['destinationWarehouse']->id)
            ->where('product_id', $product->id)
            ->value('quantity'))->toBe('5.000')
        ->and((string) $transitNet)->toBe('0')
        ->and($transfer->receipts()->count())->toBe(2)
        ->and($completeBlockers)->not->toContain('کالای در راه مربوط به شعبه وجود دارد.');
});

it('preserves batch identity on a full cross-branch receipt', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-BATCH',
        'name' => 'کالای لات‌دار انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
        'track_batches' => true,
    ]);
    $context['destinationBranch']->update(['valuation_method' => 'fifo']);
    $batch = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'CROSS-BATCH',
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-batch-opening',
        movementType: InventoryMovementType::Opening,
        batchAllocations: [[
            'product_batch_id' => $batch->id,
            'quantity' => '5.000',
        ]],
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '3']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $item = $transfer->items()->firstOrFail();

    expect(fn () => app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '2']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-batch-partial',
    ))->toThrow(DomainException::class);

    app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '3']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-batch-receive',
    );
    $destinationLayer = InventoryCostLayer::query()
        ->where('warehouse_id', $context['destinationWarehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($destinationLayer->product_batch_id)->toBe($batch->id)
        ->and($destinationLayer->quantity_remaining)->toBe('3.000')
        ->and($destinationLayer->value_remaining)->toBe('300.00');
});

it('records a controlled discrepancy for the remaining goods in transit', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-DISCREPANCY',
        'name' => 'کالای مغایرت انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $inventory = app(InventoryService::class);
    $inventory->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 4,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-discrepancy-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '4']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $item = $transfer->items()->firstOrFail();
    app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '2']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-discrepancy-receive',
    );
    $resolved = app(InventoryTransferService::class)->recordDiscrepancy(
        $transfer,
        $context['fiscalYear']->starts_on->toDateString(),
        'کمبود دو واحد در هنگام تحویل به شعبه مقصد',
        $context['manager'],
    );
    $lossAccount = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '5107')
        ->firstOrFail();
    $loss = JournalEntryLine::query()
        ->where('account_id', $lossAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query->where('status', JournalEntryStatus::Posted))
        ->sum('debit');
    $discrepancyTransitAccount = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1109')
        ->firstOrFail();

    $transitAfterDiscrepancy = JournalEntryLine::query()
        ->where('account_id', $discrepancyTransitAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query->where('status', JournalEntryStatus::Posted))
        ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')
        ->value('net');

    expect($resolved->status)->toBe('discrepancy')
        ->and($resolved->discrepancies)->toHaveCount(1)
        ->and((string) $loss)->toBe('200')
        ->and((string) $transitAfterDiscrepancy)->toBe('0')
        ->and(DB::table('audit_logs')
            ->where('event', 'inventory_transfer_discrepancy_recorded')
            ->where('auditable_type', InventoryTransfer::class)
            ->where('auditable_id', $transfer->id)
            ->exists())->toBeTrue();
});

it('requires the receiver to be on the destination branch', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-AUTH',
        'name' => 'کالای کنترل دسترسی انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 3,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-auth-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '3']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $item = $transfer->items()->firstOrFail();
    $payload = [
        'submission_token' => fake()->uuid(),
        'receipt_date' => $context['fiscalYear']->starts_on->toDateString(),
        'items' => [['transfer_item_id' => $item->id, 'quantity' => '3']],
    ];

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.receive', $transfer), $payload)
        ->assertForbidden();

    app(BranchContextService::class)->switch($context['manager'], $context['destinationBranch']);

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.receive', $transfer), [
            ...$payload,
            'submission_token' => fake()->uuid(),
            'receipt_date' => $context['fiscalYear']->starts_on->subDay()->toDateString(),
        ])
        ->assertSessionHasErrors('receive');

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.receive', $transfer), $payload)
        ->assertRedirect(route('inventory-transfers.show', $transfer))
        ->assertSessionHasNoErrors();

    expect($transfer->refresh()->status)->toBe('received');
});

it('renders the transfer detail page only for the source and destination branches', function () {
    $this->withoutVite();
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-SHOW',
        'name' => 'کالای نمایش انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-show-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '2']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $sourceUser = User::factory()->create();
    $sourceUser->forceFill([
        'role' => UserRole::Warehouse,
        'branch_id' => $context['sourceBranch']->id,
        'email_verified_at' => now(),
    ])->save();
    $destinationUser = User::factory()->create();
    $destinationUser->forceFill([
        'role' => UserRole::Warehouse,
        'branch_id' => $context['destinationBranch']->id,
        'email_verified_at' => now(),
    ])->save();
    $otherBranch = Branch::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'CROSS-OTHER',
        'name' => 'شعبه دیگر',
        'is_default' => false,
        'is_active' => true,
    ]);
    $otherUser = User::factory()->create();
    $otherUser->forceFill([
        'role' => UserRole::Warehouse,
        'branch_id' => $otherBranch->id,
        'email_verified_at' => now(),
    ])->save();

    $this->actingAs($sourceUser)
        ->get(route('inventory-transfers.show', $transfer))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('inventory/transfers/Show')
            ->where('transfer.id', $transfer->id)
            ->where('transfer.can_receive', false)
            ->where('transfer.is_source_branch', true));

    $this->actingAs($destinationUser)
        ->get(route('inventory-transfers.show', $transfer))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('inventory/transfers/Show')
            ->where('transfer.can_receive', true)
            ->where('transfer.is_destination_branch', true));

    $this->actingAs($otherUser)
        ->get(route('inventory-transfers.show', $transfer))
        ->assertNotFound();
});

it('rejects a destination branch that does not match the destination warehouse', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-MISMATCH',
        'name' => 'کالای اعتبارسنجی مقصد',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.store'), [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_branch_id' => $context['sourceBranch']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ])
        ->assertSessionHasErrors('destination_branch_id');

    expect(InventoryTransfer::query()->count())->toBe(0);
});

it('forbids dispatching to a branch the user cannot access', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-ACCESS',
        'name' => 'کالای دسترسی شعبه',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-access-opening',
        movementType: InventoryMovementType::Opening,
    );
    $accountant = User::factory()->create();
    $accountant->forceFill([
        'role' => UserRole::Accountant,
        'branch_id' => $context['sourceBranch']->id,
        'email_verified_at' => now(),
    ])->save();

    $this->actingAs($accountant)
        ->post(route('inventory-transfers.store'), [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_branch_id' => $context['destinationBranch']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '2']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ])
        ->assertForbidden();

    expect(InventoryTransfer::query()->count())->toBe(0);
});

it('requires manager approval to record a transfer discrepancy', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-APPROVAL',
        'name' => 'کالای تأیید مغایرت',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 3,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-approval-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '3']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $accountant = User::factory()->create();
    $accountant->forceFill([
        'role' => UserRole::Accountant,
        'branch_id' => $context['sourceBranch']->id,
        'email_verified_at' => now(),
    ])->save();
    $payload = [
        'discrepancy_date' => $context['fiscalYear']->starts_on->toDateString(),
        'reason' => 'کمبود کالا در هنگام تحویل به شعبه مقصد',
    ];

    $this->actingAs($accountant)
        ->post(route('inventory-transfers.discrepancy', $transfer), $payload)
        ->assertForbidden();

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.discrepancy', $transfer), $payload)
        ->assertForbidden();

    app(BranchContextService::class)->switch($context['manager'], $context['destinationBranch']);

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.discrepancy', $transfer), [
            ...$payload,
            'discrepancy_date' => $context['fiscalYear']->starts_on->subDay()->toDateString(),
        ])
        ->assertSessionHasErrors('discrepancy');

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.discrepancy', $transfer), $payload)
        ->assertRedirect(route('inventory-transfers.show', $transfer))
        ->assertSessionHasNoErrors();

    expect($transfer->refresh()->status)->toBe('discrepancy');
});

it('moves serials through in-transit status and restores them at the destination', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-SERIAL',
        'name' => 'کالای سریال‌دار انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
        'track_serials' => true,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-serial-opening',
        movementType: InventoryMovementType::Opening,
        serialNumbers: ['CROSS-SN-1', 'CROSS-SN-2'],
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '2']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $serials = ProductSerial::query()
        ->where('product_id', $product->id)
        ->orderBy('serial_number')
        ->get();

    expect($serials)->toHaveCount(2)
        ->and($serials->every(
            fn (ProductSerial $serial): bool => $serial->status === ProductSerialStatus::InTransit
                && $serial->warehouse_id === null,
        ))->toBeTrue();

    $item = $transfer->items()->firstOrFail();
    app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '2']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-serial-receive',
    );
    $serials->each->refresh();

    expect($serials->every(
        fn (ProductSerial $serial): bool => $serial->status === ProductSerialStatus::Available
            && (int) $serial->warehouse_id === (int) $context['destinationWarehouse']->id,
    ))->toBeTrue()
        ->and($transfer->refresh()->status)->toBe('received');
});

it('voids in-transit serials when a discrepancy is approved', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-SERIAL-LOSS',
        'name' => 'کالای سریال‌دار مغایرت',
        'purchase_price' => 100,
        'sale_price' => 150,
        'track_serials' => true,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-serial-loss-opening',
        movementType: InventoryMovementType::Opening,
        serialNumbers: ['CROSS-SN-LOSS'],
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    app(InventoryTransferService::class)->recordDiscrepancy(
        $transfer,
        $context['fiscalYear']->starts_on->toDateString(),
        'سریال در مسیر انتقال مفقود شده است',
        $context['manager'],
    );
    $serial = ProductSerial::query()
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($serial->status)->toBe(ProductSerialStatus::Void)
        ->and($serial->warehouse_id)->toBeNull();
});

it('accepts zero lines as a skipped partial receipt and reports all open in-transit rows', function () {
    $context = crossBranchTransferContext();
    $first = Product::query()->create([
        'code' => 'CROSS-P-ZERO-A',
        'name' => 'کالای دریافت‌شده',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $second = Product::query()->create([
        'code' => 'CROSS-P-ZERO-B',
        'name' => 'کالای باقی‌مانده در راه',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $inventory = app(InventoryService::class);

    foreach ([$first, $second] as $index => $product) {
        $inventory->receive(
            warehouseId: $context['sourceWarehouse']->id,
            productId: $product->id,
            quantity: 2,
            unitCost: 100,
            movementDate: $context['fiscalYear']->starts_on->toDateString(),
            idempotencyKey: 'cross-zero-opening-'.$index,
            movementType: InventoryMovementType::Opening,
        );
    }

    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [
                ['product_id' => $first->id, 'quantity' => '2'],
                ['product_id' => $second->id, 'quantity' => '2'],
            ],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $items = $transfer->items()->get()->keyBy('product_id');

    $partial = app(InventoryTransferService::class)->receive(
        $transfer,
        [
            ['transfer_item_id' => $items[$first->id]->id, 'quantity' => '2'],
            ['transfer_item_id' => $items[$second->id]->id, 'quantity' => '0'],
        ],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-zero-receive',
    );
    $openRows = app(InventoryTransferService::class)->paginate(
        $context['store'],
        ['status' => 'open_transit'],
        $context['destinationBranch']->id,
        false,
    )->items();

    expect($partial->status)->toBe('partially_received')
        ->and($partial->receipts()->count())->toBe(1)
        ->and($partial->receipts()->firstOrFail()->items()->count())->toBe(1)
        ->and((string) InventoryBalance::query()
            ->where('warehouse_id', $context['destinationWarehouse']->id)
            ->where('product_id', $first->id)
            ->value('quantity'))->toBe('2.000')
        ->and(InventoryBalance::query()
            ->where('warehouse_id', $context['destinationWarehouse']->id)
            ->where('product_id', $second->id)
            ->exists())->toBeFalse()
        ->and($items[$second->id]->refresh()->remainingQuantity())->toBe('2.000')
        ->and($openRows)->toHaveCount(1)
        ->and($openRows[0]['status'])->toBe('partially_received');

    $complete = app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $items[$second->id]->id, 'quantity' => '2']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-zero-receive-complete',
    );

    expect($complete->status)->toBe('received')
        ->and(app(InventoryTransferService::class)->paginate(
            $context['store'],
            ['status' => 'open_transit'],
            $context['destinationBranch']->id,
            false,
        )->items())->toBe([]);
});

it('reverses a partially received transfer with approvals from both branches', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-REVERSAL',
        'name' => 'کالای ابطال انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-reversal-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '5']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $item = $transfer->items()->firstOrFail();
    app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '2']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-reversal-receive',
    );
    $receipt = $transfer->receipts()->firstOrFail();
    $this->actingAs($context['manager']);
    $reason = 'ابطال انتقال به دلیل توقف عملیات شعبه مقصد';

    $first = app(InventoryTransferService::class)->requestReversal(
        $transfer,
        $context['sourceBranch'],
        $reason,
        $context['manager'],
    );

    expect($first->status)->toBe('partially_received')
        ->and($first->reversal_requested_at)->not->toBeNull()
        ->and($first->reversal_source_approved_at)->not->toBeNull()
        ->and($first->reversal_destination_approved_at)->toBeNull()
        ->and($first->reversed_at)->toBeNull();

    app(BranchContextService::class)->switch($context['manager'], $context['destinationBranch']);

    $second = app(InventoryTransferService::class)->requestReversal(
        $transfer,
        $context['destinationBranch'],
        $reason,
        $context['manager'],
    );
    $sourceBalance = InventoryBalance::query()
        ->where('warehouse_id', $context['sourceWarehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $destinationBalance = InventoryBalance::query()
        ->where('warehouse_id', $context['destinationWarehouse']->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $transitAccount = Account::query()
        ->where('store_id', $context['store']->id)
        ->where('code', '1109')
        ->firstOrFail();
    $transitNet = JournalEntryLine::query()
        ->where('account_id', $transitAccount->id)
        ->whereHas('journalEntry', fn ($query) => $query->where('status', JournalEntryStatus::Posted))
        ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')
        ->value('net');
    $dispatchEntry = JournalEntry::query()->findOrFail($second->source_journal_entry_id);
    $receiptEntry = JournalEntry::query()->findOrFail($receipt->journal_entry_id);

    expect($second->status)->toBe('reversed')
        ->and($second->reversed_at)->not->toBeNull()
        ->and($second->reversal_journal_entry_id)->not->toBeNull()
        ->and($sourceBalance->quantity)->toBe('5.000')
        ->and($destinationBalance->quantity)->toBe('0.000')
        ->and((string) $transitNet)->toBe('0')
        ->and($dispatchEntry->reversal()->exists())->toBeTrue()
        ->and($receiptEntry->reversal()->exists())->toBeTrue()
        ->and(DB::table('audit_logs')
            ->where('event', 'inventory_transfer_reversal_approved')
            ->where('auditable_type', InventoryTransfer::class)
            ->where('auditable_id', $transfer->id)
            ->count())->toBe(2)
        ->and(DB::table('audit_logs')
            ->where('event', 'inventory_transfer_reversed')
            ->where('auditable_type', InventoryTransfer::class)
            ->where('auditable_id', $transfer->id)
            ->exists())->toBeTrue();
});

it('lets managers view aggregate transfer reports and forbids non-managers', function () {
    $this->withoutVite();
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-AGGREGATE',
        'name' => 'کالای گزارش تجمیعی انتقال',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-aggregate-opening',
        movementType: InventoryMovementType::Opening,
    );
    app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $otherBranch = Branch::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'CROSS-REPORT-OTHER',
        'name' => 'شعبه گزارش دیگر',
        'is_default' => false,
        'is_active' => true,
    ]);
    app(BranchContextService::class)->switch($context['manager'], $otherBranch);

    $this->actingAs($context['manager'])
        ->get(route('inventory-transfers.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('inventory/transfers/Index')
            ->where('filters.branch_scope', 'active')
            ->where('can_aggregate_branches', true)
            ->where('transfers.total', 0));

    $this->actingAs($context['manager'])
        ->get(route('inventory-transfers.index', ['branch_scope' => 'all']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.branch_scope', 'all')
            ->where('transfers.total', 1));

    $accountant = User::factory()->create();
    $accountant->forceFill([
        'role' => UserRole::Accountant,
        'branch_id' => $context['sourceBranch']->id,
        'email_verified_at' => now(),
    ])->save();

    $this->actingAs($accountant)
        ->get(route('inventory-transfers.index', ['branch_scope' => 'all']))
        ->assertForbidden();
});

it('requires manager authorization and both branch approvals on the reversal endpoint', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-REVERSAL-HTTP',
        'name' => 'کالای ابطال از مسیر HTTP',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-reversal-http-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $accountant = User::factory()->create();
    $accountant->forceFill([
        'role' => UserRole::Accountant,
        'branch_id' => $context['sourceBranch']->id,
        'email_verified_at' => now(),
    ])->save();
    $payload = ['reason' => 'ابطال انتقال از مسیر کنترل‌شده HTTP'];

    $this->actingAs($accountant)
        ->post(route('inventory-transfers.reversal', $transfer), $payload)
        ->assertForbidden();

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.reversal', $transfer), $payload)
        ->assertRedirect(route('inventory-transfers.show', $transfer))
        ->assertSessionHasNoErrors();

    expect($transfer->refresh()->reversal_source_approved_at)->not->toBeNull()
        ->and($transfer->reversal_destination_approved_at)->toBeNull()
        ->and($transfer->status)->toBe('in_transit');

    app(BranchContextService::class)->switch($context['manager'], $context['destinationBranch']);

    $this->actingAs($context['manager'])
        ->post(route('inventory-transfers.reversal', $transfer), $payload)
        ->assertRedirect(route('inventory-transfers.show', $transfer))
        ->assertSessionHasNoErrors();

    expect($transfer->refresh()->status)->toBe('reversed');
});

it('restores serials to the source branch when an in-transit transfer is reversed', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-REVERSAL-SERIAL',
        'name' => 'کالای سریال‌دار ابطال',
        'purchase_price' => 100,
        'sale_price' => 150,
        'track_serials' => true,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-reversal-serial-opening',
        movementType: InventoryMovementType::Opening,
        serialNumbers: ['CROSS-REVERSAL-SN'],
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $reason = 'ابطال انتقال سریال‌دار در مسیر';

    app(InventoryTransferService::class)->requestReversal(
        $transfer,
        $context['sourceBranch'],
        $reason,
        $context['manager'],
    );
    app(InventoryTransferService::class)->requestReversal(
        $transfer,
        $context['destinationBranch'],
        $reason,
        $context['manager'],
    );
    $serial = ProductSerial::query()
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($transfer->refresh()->status)->toBe('reversed')
        ->and($serial->status)->toBe(ProductSerialStatus::Available)
        ->and((int) $serial->warehouse_id)->toBe((int) $context['sourceWarehouse']->id);
});

it('blocks reversal when later stock movement exists for the transferred product', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-REVERSAL-LATER',
        'name' => 'کالای دارای گردش بعدی',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $inventory = app(InventoryService::class);
    $inventory->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-later-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $inventory->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 110,
        movementDate: $context['fiscalYear']->starts_on->addDay()->toDateString(),
        idempotencyKey: 'cross-later-purchase',
        movementType: InventoryMovementType::Purchase,
    );
    $reason = 'ابطال انتقال با وجود گردش بعدی کالا';
    app(InventoryTransferService::class)->requestReversal(
        $transfer,
        $context['sourceBranch'],
        $reason,
        $context['manager'],
    );

    expect(fn () => app(InventoryTransferService::class)->requestReversal(
        $transfer,
        $context['destinationBranch'],
        $reason,
        $context['manager'],
    ))->toThrow(DomainException::class);

    $transfer->refresh();

    expect($transfer->status)->toBe('in_transit')
        ->and($transfer->reversal_destination_approved_at)->toBeNull();
});

it('blocks deactivating a destination branch or warehouse while a transfer is open', function () {
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-DEACTIVATE',
        'name' => 'کالای کنترل غیرفعال‌سازی',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-deactivate-opening',
        movementType: InventoryMovementType::Opening,
    );
    app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '1']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );

    expect(fn () => app(WarehouseService::class)->setActive(
        $context['destinationWarehouse'],
        false,
        $context['manager'],
    ))->toThrow(DomainException::class)
        ->and(fn () => app(BranchManagementService::class)->updateStatus(
            $context['destinationBranch'],
            false,
        ))->toThrow(DomainException::class);
});

it('attributes account 1109 to the source branch through the branch dimension', function () {
    $this->withoutVite();
    $context = crossBranchTransferContext();
    $product = Product::query()->create([
        'code' => 'CROSS-P-TRANSIT-REPORT',
        'name' => 'کالای گزارش کالای در راه',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    app(InventoryService::class)->receive(
        warehouseId: $context['sourceWarehouse']->id,
        productId: $product->id,
        quantity: 4,
        unitCost: 100,
        movementDate: $context['fiscalYear']->starts_on->toDateString(),
        idempotencyKey: 'cross-transit-report-opening',
        movementType: InventoryMovementType::Opening,
    );
    $transfer = app(InventoryTransferService::class)->transfer(
        $context['store'],
        [
            'submission_token' => fake()->uuid(),
            'source_warehouse_id' => $context['sourceWarehouse']->id,
            'destination_warehouse_id' => $context['destinationWarehouse']->id,
            'items' => [['product_id' => $product->id, 'quantity' => '4']],
            'transfer_date' => $context['fiscalYear']->starts_on->toDateString(),
        ],
        $context['manager'],
    );
    $reports = app(GoodsInTransitReportService::class);
    $before = $reports->report($context['store'], now()->toDateString());
    $sourceRow = collect($before['branches'])
        ->firstWhere('source_branch_id', $context['sourceBranch']->id);

    expect($before['summary']['reconciled'])->toBeTrue()
        ->and($before['summary']['gl_balance'])->toBe('400.00')
        ->and($before['summary']['open_cost'])->toBe('400.00')
        ->and($sourceRow['gl_balance'])->toBe('400.00')
        ->and($sourceRow['transfers'][0]['transfer_number'])->toBe($transfer->transfer_number);

    $item = $transfer->items()->firstOrFail();
    app(InventoryTransferService::class)->receive(
        $transfer,
        [['transfer_item_id' => $item->id, 'quantity' => '4']],
        $context['fiscalYear']->starts_on->toDateString(),
        $context['manager'],
        'cross-transit-report-receive',
    );
    $after = $reports->report($context['store'], now()->toDateString());

    expect($after['summary']['reconciled'])->toBeTrue()
        ->and($after['summary']['gl_balance'])->toBe('0.00')
        ->and($after['summary']['open_cost'])->toBe('0.00');

    $this->actingAs($context['manager'])
        ->get(route('reports.goods-in-transit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reports/GoodsInTransit')
            ->where('report.summary.reconciled', true));
});
