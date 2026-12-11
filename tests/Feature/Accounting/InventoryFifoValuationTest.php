<?php

use App\Enums\InventoryMovementType;
use App\Enums\ValuationMethod;
use App\Models\InventoryBalance;
use App\Models\InventoryBatchBalance;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementBatch;
use App\Models\InventoryMovementCostAllocation;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Store;
use App\Models\Warehouse;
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

function fifoAllocationValue(InventoryMovement $movement): string
{
    return $movement->costAllocations()
        ->get()
        ->reduce(
            fn (string $sum, InventoryMovementCostAllocation $allocation): string => Decimal::add(
                $sum,
                $allocation->total_cost,
                Decimal::MONEY_SCALE,
            ),
            '0.00',
        );
}

function fifoLayerValue(Warehouse $warehouse, Product $product): string
{
    return InventoryCostLayer::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_id', $product->id)
        ->get()
        ->reduce(
            fn (string $sum, InventoryCostLayer $layer): string => Decimal::add(
                $sum,
                $layer->value_remaining,
                Decimal::MONEY_SCALE,
            ),
            '0.00',
        );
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

it('consumes the explicitly selected lot even when an older lot exists', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $service = app(InventoryService::class);
    $batchA = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-A',
    ]);
    $batchB = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-B',
    ]);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-lot-in-a',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batchA->id,
            'quantity' => '5.000',
        ]],
    );
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 200,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-lot-in-b',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batchB->id,
            'quantity' => '5.000',
        ]],
    );

    $issue = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 3,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-lot-out-b',
        batchAllocations: [[
            'product_batch_id' => $batchB->id,
            'quantity' => '3.000',
        ]],
    );

    $layerA = InventoryCostLayer::query()
        ->where('product_batch_id', $batchA->id)
        ->firstOrFail();
    $layerB = InventoryCostLayer::query()
        ->where('product_batch_id', $batchB->id)
        ->firstOrFail();
    $assignment = InventoryMovementBatch::query()
        ->where('inventory_movement_id', $issue->id)
        ->firstOrFail();

    expect($issue->total_cost)->toBe('600.00')
        ->and($issue->unit_cost)->toBe('200.0000')
        ->and($layerA->quantity_remaining)->toBe('5.000')
        ->and($layerA->value_remaining)->toBe('500.00')
        ->and($layerB->quantity_remaining)->toBe('2.000')
        ->and($layerB->value_remaining)->toBe('400.00')
        ->and($assignment->product_batch_id)->toBe($batchB->id)
        ->and($assignment->total_cost)->toBe('600.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe(
            InventoryBalance::query()
                ->where('warehouse_id', $warehouse->id)
                ->where('product_id', $product->id)
                ->firstOrFail()
                ->inventory_value,
        );
});

it('consumes multiple fifo layers inside the same selected lot', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $service = app(InventoryService::class);
    $batch = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-MULTI',
    ]);

    foreach ([100, 120] as $index => $unitCost) {
        $service->receive(
            warehouseId: $warehouse->id,
            productId: $product->id,
            quantity: 5,
            unitCost: $unitCost,
            movementDate: '2026-10-'.(22 + $index),
            idempotencyKey: 'fifo-lot-multi-in-'.$index,
            movementType: InventoryMovementType::Purchase,
            batchAllocations: [[
                'product_batch_id' => $batch->id,
                'quantity' => '5.000',
            ]],
        );
    }

    $issue = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 7,
        movementDate: '2026-10-25',
        idempotencyKey: 'fifo-lot-multi-out',
        batchAllocations: [[
            'product_batch_id' => $batch->id,
            'quantity' => '7.000',
        ]],
    );

    $layers = InventoryCostLayer::query()
        ->where('product_batch_id', $batch->id)
        ->orderBy('id')
        ->get();

    expect($issue->total_cost)->toBe('740.00')
        ->and($issue->unit_cost)->toBe('105.7143')
        ->and($layers)->toHaveCount(2)
        ->and($layers[0]->status)->toBe('exhausted')
        ->and($layers[0]->value_remaining)->toBe('0.00')
        ->and($layers[1]->quantity_remaining)->toBe('3.000')
        ->and($layers[1]->value_remaining)->toBe('360.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe('360.00');
});

it('restores a sales return to the original lot layer', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $service = app(InventoryService::class);
    $batch = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-RETURN',
    ]);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-return-in',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batch->id,
            'quantity' => '5.000',
        ]],
    );
    $sale = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-return-sale',
        batchAllocations: [[
            'product_batch_id' => $batch->id,
            'quantity' => '5.000',
        ]],
    );
    $originalLayer = InventoryCostLayer::query()->firstOrFail();

    $return = $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 3,
        unitCost: 100,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-return-sales-return',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '300.00',
        batchAllocations: [[
            'product_batch_id' => $batch->id,
            'quantity' => '3.000',
        ]],
        costSourceMovement: $sale,
    );

    $reversed = InventoryCostLayer::query()
        ->whereKeyNot($originalLayer->id)
        ->firstOrFail();
    $batchBalance = InventoryBatchBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_batch_id', $batch->id)
        ->firstOrFail();

    expect($return->cost_source_movement_id)->toBe($sale->id)
        ->and($return->total_cost)->toBe('300.00')
        ->and($originalLayer->refresh()->status)->toBe('exhausted')
        ->and($originalLayer->quantity_remaining)->toBe('0.000')
        ->and($reversed->product_batch_id)->toBe($batch->id)
        ->and($reversed->source_layer_id)->toBe($originalLayer->id)
        ->and($reversed->quantity_received)->toBe('3.000')
        ->and($reversed->value_received)->toBe('300.00')
        ->and($batchBalance->quantity)->toBe('3.000')
        ->and(fifoLayerValue($warehouse, $product))->toBe('300.00');
});

it('returns quantity to an open source layer without creating a duplicate', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $service = app(InventoryService::class);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-open-return-in',
        movementType: InventoryMovementType::Purchase,
    );
    $sale = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 4,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-open-return-sale',
    );

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-open-return-return',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '200.00',
        costSourceMovement: $sale,
    );

    $layer = InventoryCostLayer::query()->firstOrFail();

    expect(InventoryCostLayer::query()->count())->toBe(1)
        ->and($layer->quantity_remaining)->toBe('8.000')
        ->and($layer->value_remaining)->toBe('800.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe('800.00');
});

it('consumes the original purchase layer on a purchase return', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $service = app(InventoryService::class);
    $batchA = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-PR-A',
    ]);
    $batchB = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-PR-B',
    ]);

    $purchase = $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 150,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-purchase-return-in',
        movementType: InventoryMovementType::Purchase,
        exactTotalCost: '1500.00',
        batchAllocations: [
            [
                'product_batch_id' => $batchA->id,
                'quantity' => '5.000',
                'total_cost' => '500.00',
            ],
            [
                'product_batch_id' => $batchB->id,
                'quantity' => '5.000',
                'total_cost' => '1000.00',
            ],
        ],
    );

    $return = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-purchase-return-out',
        movementType: InventoryMovementType::PurchaseReturn,
        batchAllocations: [[
            'product_batch_id' => $batchB->id,
            'quantity' => '2.000',
        ]],
        costSourceMovement: $purchase,
    );

    $layerA = InventoryCostLayer::query()
        ->where('product_batch_id', $batchA->id)
        ->firstOrFail();
    $layerB = InventoryCostLayer::query()
        ->where('product_batch_id', $batchB->id)
        ->firstOrFail();

    expect($return->total_cost)->toBe('400.00')
        ->and($return->cost_source_movement_id)->toBe($purchase->id)
        ->and($layerA->quantity_remaining)->toBe('5.000')
        ->and($layerA->value_remaining)->toBe('500.00')
        ->and($layerB->quantity_remaining)->toBe('3.000')
        ->and($layerB->value_remaining)->toBe('600.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe('1100.00');
});

it('transfers fifo layers with their exact lot cost and identity', function () {
    ['store' => $store, 'branch' => $branch, 'warehouse' => $source, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $destination = Warehouse::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'code' => 'WH-FIFO-2',
        'name' => 'انبار دوم FIFO',
        'is_default' => false,
        'is_active' => true,
    ]);
    $service = app(InventoryService::class);
    $batchA = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-TRANSFER-A',
    ]);
    $batchB = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-TRANSFER-B',
    ]);

    $service->receive(
        warehouseId: $source->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-transfer-in-a',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batchA->id,
            'quantity' => '5.000',
        ]],
    );
    $service->receive(
        warehouseId: $source->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 200,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-transfer-in-b',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batchB->id,
            'quantity' => '5.000',
        ]],
    );

    $movements = $service->transfer(
        sourceWarehouseId: $source->id,
        destinationWarehouseId: $destination->id,
        productId: $product->id,
        quantity: 7,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-transfer-out',
    );

    $sourceLayers = InventoryCostLayer::query()
        ->where('warehouse_id', $source->id)
        ->orderBy('id')
        ->get();
    $destinationLayers = InventoryCostLayer::query()
        ->where('warehouse_id', $destination->id)
        ->orderBy('id')
        ->get();
    $destinationBalance = InventoryBalance::query()
        ->where('warehouse_id', $destination->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($movements['out']->total_cost)->toBe('900.00')
        ->and($movements['in']->total_cost)->toBe('900.00')
        ->and($sourceLayers[0]->status)->toBe('exhausted')
        ->and($sourceLayers[1]->quantity_remaining)->toBe('3.000')
        ->and($sourceLayers[1]->value_remaining)->toBe('600.00')
        ->and($destinationLayers)->toHaveCount(2)
        ->and($destinationLayers[0]->product_batch_id)->toBe($batchA->id)
        ->and($destinationLayers[0]->quantity_remaining)->toBe('5.000')
        ->and($destinationLayers[0]->value_remaining)->toBe('500.00')
        ->and($destinationLayers[1]->product_batch_id)->toBe($batchB->id)
        ->and($destinationLayers[1]->quantity_remaining)->toBe('2.000')
        ->and($destinationLayers[1]->value_remaining)->toBe('400.00')
        ->and($destinationBalance->quantity)->toBe('7.000')
        ->and($destinationBalance->inventory_value)->toBe('900.00')
        ->and(fifoLayerValue($destination, $product))->toBe('900.00');
});

it('rejects a lot issue when the selected lot has no cost layers', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true]);
    $service = app(InventoryService::class);
    $batch = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-EMPTY',
    ]);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-empty-in',
        movementType: InventoryMovementType::Opening,
    );

    expect(fn () => $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-empty-out',
        batchAllocations: [[
            'product_batch_id' => $batch->id,
            'quantity' => '2.000',
        ]],
    ))->toThrow(DomainException::class);

    $layer = InventoryCostLayer::query()->firstOrFail();
    $balance = InventoryBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($layer->quantity_remaining)->toBe('5.000')
        ->and($balance->quantity)->toBe('5.000')
        ->and(fifoLayerValue($warehouse, $product))->toBe('500.00');
});

it('restores a partial sales return to the most recently consumed fifo layer', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $service = app(InventoryService::class);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-return-order-in-1',
        movementType: InventoryMovementType::Purchase,
    );
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 200,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-return-order-in-2',
        movementType: InventoryMovementType::Purchase,
    );
    $sale = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 7,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-return-order-sale',
    );

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 200,
        movementDate: '2026-10-25',
        idempotencyKey: 'fifo-return-order-return',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '400.00',
        costSourceMovement: $sale,
    );

    $layers = InventoryCostLayer::query()->orderBy('id')->get();

    expect($layers)->toHaveCount(2)
        ->and($layers[0]->status)->toBe('exhausted')
        ->and($layers[0]->value_remaining)->toBe('0.00')
        ->and($layers[1]->quantity_remaining)->toBe('5.000')
        ->and($layers[1]->value_remaining)->toBe('1000.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe('1000.00');
});

it('picks serials from the explicitly selected lot on issue', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $product->update(['track_batches' => true, 'track_serials' => true]);
    $service = app(InventoryService::class);
    $batchA = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-SERIAL-A',
    ]);
    $batchB = ProductBatch::query()->create([
        'product_id' => $product->id,
        'batch_number' => 'LOT-SERIAL-B',
    ]);

    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-serial-lot-in-a',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batchA->id,
            'quantity' => '2.000',
        ]],
        serialNumbers: ['SERIAL-A-1', 'SERIAL-A-2'],
    );
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 200,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-serial-lot-in-b',
        movementType: InventoryMovementType::Purchase,
        batchAllocations: [[
            'product_batch_id' => $batchB->id,
            'quantity' => '2.000',
        ]],
        serialNumbers: ['SERIAL-B-1', 'SERIAL-B-2'],
    );

    $issue = $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 1,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-serial-lot-out-b',
        batchAllocations: [[
            'product_batch_id' => $batchB->id,
            'quantity' => '1.000',
        ]],
    );

    $serialAssignment = $issue->serialAssignments()
        ->with('serial')
        ->firstOrFail();

    expect($issue->total_cost)->toBe('200.00')
        ->and($serialAssignment->serial->product_batch_id)->toBe($batchB->id)
        ->and(InventoryBatchBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_batch_id', $batchA->id)
            ->firstOrFail()
            ->quantity)->toBe('2.000')
        ->and(InventoryBatchBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_batch_id', $batchB->id)
            ->firstOrFail()
            ->quantity)->toBe('1.000');
});

it('rejects a sales return whose cost source belongs to another product', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $service = app(InventoryService::class);
    $other = Product::query()->create([
        'code' => 'FIFO-OTHER-SOURCE',
        'name' => 'کالای منبع دیگر',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-source-guard-in',
        movementType: InventoryMovementType::Opening,
    );
    $otherMovement = $service->receive(
        warehouseId: $warehouse->id,
        productId: $other->id,
        quantity: 5,
        unitCost: 80,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-source-guard-other',
        movementType: InventoryMovementType::Opening,
    );

    expect(fn () => $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 1,
        unitCost: 100,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-source-guard-return',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '100.00',
        costSourceMovement: $otherMovement,
    ))->toThrow(DomainException::class);

    $balance = InventoryBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($balance->quantity)->toBe('10.000')
        ->and($balance->inventory_value)->toBe('1000.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe('1000.00');
});

it('rejects a purchase return whose cost source belongs to another product', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $service = app(InventoryService::class);
    $other = Product::query()->create([
        'code' => 'FIFO-OTHER-PURCHASE-SOURCE',
        'name' => 'کالای منبع خرید دیگر',
        'purchase_price' => 100,
        'sale_price' => 150,
    ]);
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-source-guard-purchase-in',
        movementType: InventoryMovementType::Opening,
    );
    $otherMovement = $service->receive(
        warehouseId: $warehouse->id,
        productId: $other->id,
        quantity: 5,
        unitCost: 80,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-source-guard-purchase-other',
        movementType: InventoryMovementType::Opening,
    );

    expect(fn () => $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 1,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-source-guard-purchase-return',
        movementType: InventoryMovementType::PurchaseReturn,
        costSourceMovement: $otherMovement,
    ))->toThrow(DomainException::class);

    $balance = InventoryBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($balance->quantity)->toBe('10.000')
        ->and($balance->inventory_value)->toBe('1000.00')
        ->and(fifoLayerValue($warehouse, $product))->toBe('1000.00');
});

it('finds the original purchase lineage after sale, return, and transfer round trip', function () {
    ['store' => $store, 'branch' => $branch, 'warehouse' => $source, 'product' => $product] = fifoValuationContext();
    $destination = Warehouse::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'code' => 'WH-FIFO-ROUNDTRIP',
        'name' => 'انبار رفت و برگشت FIFO',
        'is_default' => false,
        'is_active' => true,
    ]);
    $service = app(InventoryService::class);
    $purchase = $service->receive(
        warehouseId: $source->id,
        productId: $product->id,
        quantity: 10,
        unitCost: 100,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-lineage-purchase',
        movementType: InventoryMovementType::Purchase,
    );
    $sale = $service->issue(
        warehouseId: $source->id,
        productId: $product->id,
        quantity: 10,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-lineage-sale',
        movementType: InventoryMovementType::Sale,
    );
    $service->receive(
        warehouseId: $source->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 100,
        movementDate: '2026-10-24',
        idempotencyKey: 'fifo-lineage-sales-return',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '200.00',
        costSourceMovement: $sale,
    );
    $service->transfer(
        sourceWarehouseId: $source->id,
        destinationWarehouseId: $destination->id,
        productId: $product->id,
        quantity: 2,
        movementDate: '2026-10-25',
        idempotencyKey: 'fifo-lineage-transfer-out',
    );
    $service->transfer(
        sourceWarehouseId: $destination->id,
        destinationWarehouseId: $source->id,
        productId: $product->id,
        quantity: 2,
        movementDate: '2026-10-26',
        idempotencyKey: 'fifo-lineage-transfer-back',
    );

    $return = $service->issue(
        warehouseId: $source->id,
        productId: $product->id,
        quantity: 2,
        movementDate: '2026-10-27',
        idempotencyKey: 'fifo-lineage-purchase-return',
        movementType: InventoryMovementType::PurchaseReturn,
        costSourceMovement: $purchase,
    );

    $layer = InventoryCostLayer::query()
        ->where('warehouse_id', $source->id)
        ->where('product_id', $product->id)
        ->orderByDesc('id')
        ->firstOrFail();
    $sourceLayer = InventoryCostLayer::query()->findOrFail($layer->source_layer_id);
    $allocation = $return->costAllocations()->firstOrFail();
    $balance = InventoryBalance::query()
        ->where('warehouse_id', $source->id)
        ->where('product_id', $product->id)
        ->firstOrFail();

    expect($return->total_cost)->toBe('200.00')
        ->and($return->cost_source_movement_id)->toBe($purchase->id)
        ->and($allocation->inventory_cost_layer_id)->toBe($layer->id)
        ->and($sourceLayer->warehouse_id)->toBe($destination->id)
        ->and($layer->quantity_remaining)->toBe('0.000')
        ->and($layer->value_remaining)->toBe('0.00')
        ->and($balance->quantity)->toBe('0.000')
        ->and($balance->inventory_value)->toBe('0.00');
});

it('rejects a sub-cent fifo partial issue without corrupting the layer', function () {
    ['warehouse' => $warehouse, 'product' => $product] = fifoValuationContext();
    $service = app(InventoryService::class);
    $service->receive(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 2,
        unitCost: 0.005,
        movementDate: '2026-10-22',
        idempotencyKey: 'fifo-sub-cent-in',
        movementType: InventoryMovementType::Opening,
    );

    expect(fn () => $service->issue(
        warehouseId: $warehouse->id,
        productId: $product->id,
        quantity: 1,
        movementDate: '2026-10-23',
        idempotencyKey: 'fifo-sub-cent-out',
    ))->toThrow(DomainException::class);

    $balance = InventoryBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $layer = InventoryCostLayer::query()->firstOrFail();

    expect($balance->quantity)->toBe('2.000')
        ->and($balance->inventory_value)->toBe('0.01')
        ->and($layer->quantity_remaining)->toBe('2.000')
        ->and($layer->value_remaining)->toBe('0.01')
        ->and(InventoryMovement::query()->where('idempotency_key', 'fifo-sub-cent-out')->exists())->toBeFalse();
});

it('keeps fifo layer parity across purchases, returns, transfers, and sales returns', function () {
    ['store' => $store, 'branch' => $branch, 'warehouse' => $main, 'product' => $product] = fifoValuationContext();
    $secondary = Warehouse::query()->create([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'code' => 'WH-FIFO-PARITY-2',
        'name' => 'انبار دوم parity',
        'is_default' => false,
        'is_active' => true,
    ]);
    $service = app(InventoryService::class);
    $firstPurchase = $service->receive(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 100,
        unitCost: 10,
        movementDate: '2026-10-01',
        idempotencyKey: 'fifo-parity-purchase-1',
        movementType: InventoryMovementType::Purchase,
    );
    $secondPurchase = $service->receive(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 50,
        unitCost: 12,
        movementDate: '2026-10-02',
        idempotencyKey: 'fifo-parity-purchase-2',
        movementType: InventoryMovementType::Purchase,
    );
    $firstSale = $service->issue(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 70,
        movementDate: '2026-10-03',
        idempotencyKey: 'fifo-parity-sale-1',
        movementType: InventoryMovementType::Sale,
    );
    $service->receive(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 20,
        unitCost: 10,
        movementDate: '2026-10-04',
        idempotencyKey: 'fifo-parity-sales-return',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '200.00',
        costSourceMovement: $firstSale,
    );
    $secondSale = $service->issue(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 60,
        movementDate: '2026-10-05',
        idempotencyKey: 'fifo-parity-sale-2',
        movementType: InventoryMovementType::Sale,
    );
    $service->issue(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 10,
        movementDate: '2026-10-06',
        idempotencyKey: 'fifo-parity-purchase-return',
        movementType: InventoryMovementType::PurchaseReturn,
        costSourceMovement: $secondPurchase,
    );
    $service->transfer(
        sourceWarehouseId: $main->id,
        destinationWarehouseId: $secondary->id,
        productId: $product->id,
        quantity: 20,
        movementDate: '2026-10-07',
        idempotencyKey: 'fifo-parity-transfer-out',
    );
    $service->transfer(
        sourceWarehouseId: $secondary->id,
        destinationWarehouseId: $main->id,
        productId: $product->id,
        quantity: 15,
        movementDate: '2026-10-08',
        idempotencyKey: 'fifo-parity-transfer-back',
    );
    $service->receive(
        warehouseId: $main->id,
        productId: $product->id,
        quantity: 5,
        unitCost: 10,
        movementDate: '2026-10-09',
        idempotencyKey: 'fifo-parity-sales-return-2',
        movementType: InventoryMovementType::SalesReturn,
        exactTotalCost: '60.00',
        costSourceMovement: $secondSale,
    );

    $mainBalance = InventoryBalance::query()
        ->where('warehouse_id', $main->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $secondaryBalance = InventoryBalance::query()
        ->where('warehouse_id', $secondary->id)
        ->where('product_id', $product->id)
        ->firstOrFail();
    $mainLayers = InventoryCostLayer::query()
        ->where('warehouse_id', $main->id)
        ->orderBy('id')
        ->get();
    $secondaryLayers = InventoryCostLayer::query()
        ->where('warehouse_id', $secondary->id)
        ->orderBy('id')
        ->get();

    $outboundMovements = InventoryMovement::query()
        ->whereIn('warehouse_id', [$main->id, $secondary->id])
        ->where('direction', 'out')
        ->get();

    foreach ($outboundMovements as $movement) {
        expect(fifoAllocationValue($movement))->toBe($movement->total_cost);
    }

    expect($mainBalance->quantity)->toBe('30.000')
        ->and($mainBalance->inventory_value)->toBe('360.00')
        ->and($secondaryBalance->quantity)->toBe('5.000')
        ->and($secondaryBalance->inventory_value)->toBe('60.00')
        ->and(fifoLayerValue($main, $product))->toBe('360.00')
        ->and(fifoLayerValue($secondary, $product))->toBe('60.00')
        ->and($mainLayers)->toHaveCount(3)
        ->and($mainLayers[0]->status)->toBe('exhausted')
        ->and($mainLayers[0]->value_remaining)->toBe('0.00')
        ->and($mainLayers[1]->quantity_remaining)->toBe('15.000')
        ->and($mainLayers[1]->value_remaining)->toBe('180.00')
        ->and($mainLayers[2]->quantity_remaining)->toBe('15.000')
        ->and($mainLayers[2]->value_remaining)->toBe('180.00')
        ->and($secondaryLayers)->toHaveCount(1)
        ->and($secondaryLayers[0]->quantity_remaining)->toBe('5.000')
        ->and($secondaryLayers[0]->value_remaining)->toBe('60.00')
        ->and($firstPurchase->cost_source_movement_id)->toBeNull()
        ->and($secondPurchase->cost_source_movement_id)->toBeNull();
});
