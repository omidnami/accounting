<?php

use App\Enums\InventoryMovementType;
use App\Enums\ValuationMethod;
use App\Models\InventoryBalance;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\Store;
use App\Services\Inventory\InventoryService;
use App\Support\Decimal;
use Database\Seeders\StoreSeeder;

function fifoValuationContext(): array
{
    app(StoreSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch;
    $branch->update(['valuation_method' => ValuationMethod::Fifo]);
    $warehouse = $branch->warehouses()->where('is_default', true)->firstOrFail();
    $product = Product::query()->create([
        'code' => 'FIFO-P-001',
        'name' => 'کالای FIFO',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);

    return compact('store', 'branch', 'warehouse', 'product');
}

it('consumes the oldest cost layers on a FIFO issue', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $service = app(InventoryService::class);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-in-1',
        movementType: InventoryMovementType::Opening,
    );
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 200,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-in-2',
    );

    $layers = InventoryCostLayer::query()->orderBy('id')->get();

    expect($layers)->toHaveCount(2)
        ->and($layers[0]->quantity_remaining)->toBe('10.000')
        ->and($layers[0]->value_remaining)->toBe('1000.00')
        ->and($layers[1]->value_remaining)->toBe('2000.00');

    $issue = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 15,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-out-1',
    );
    $balance = InventoryBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $layers = InventoryCostLayer::query()->orderBy('id')->get();
    $parity = $layers->reduce(
        fn (string $sum, InventoryCostLayer $layer): string => Decimal::add(
            $sum,
            $layer->value_remaining,
            2,
        ),
        '0.00',
    );

    expect($issue->total_cost)->toBe('2000.00')
        ->and($issue->unit_cost)->toBe('133.3333')
        ->and($issue->value_after)->toBe('1000.00')
        ->and($balance->quantity)->toBe('5.000')
        ->and($balance->inventory_value)->toBe('1000.00')
        ->and($layers[0]->status)->toBe('exhausted')
        ->and($layers[0]->quantity_remaining)->toBe('0.000')
        ->and($layers[0]->value_remaining)->toBe('0.00')
        ->and($layers[1]->quantity_remaining)->toBe('5.000')
        ->and($layers[1]->value_remaining)->toBe('1000.00')
        ->and($issue->costAllocations()->count())->toBe(2)
        ->and($parity)->toBe($balance->inventory_value);
});

it('creates a batch-aware layer for batch tracked products', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $service = app(InventoryService::class);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 4,
        unitCost: 250,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-batch-in',
        movementType: InventoryMovementType::Opening,
    );

    $layer = InventoryCostLayer::query()->firstOrFail();
    $movement = InventoryMovement::query()->where('idempotency_key', 'fifo-batch-in')->firstOrFail();

    expect($layer->product_batch_id)->not->toBeNull()
        ->and($layer->quantity_remaining)->toBe('4.000')
        ->and($layer->value_remaining)->toBe('1000.00')
        ->and($movement->batchAssignments()->count())->toBe(1);
});
