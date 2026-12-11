<?php

namespace App\Services\Inventory;

use App\Enums\InventoryDirection;
use App\Enums\InventoryMovementType;
use App\Enums\ValuationMethod;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementCostAllocation;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\Decimal;
use DomainException;
use Illuminate\Support\Collection;

class InventoryCostLayerService
{
    public function isFifo(Warehouse $warehouse): bool
    {
        return $warehouse->branch?->valuation_method === ValuationMethod::Fifo;
    }

    /**
     * Create FIFO layers for an inbound movement. Batch-tracked products keep
     * their batch identity on the layer so lot reporting remains traceable.
     *
     * @param  array<int, array{product_batch_id: int, quantity: string|int|float}>  $batchQuantities
     */
    public function recordInbound(
        InventoryMovement $movement,
        Product $product,
        Warehouse $warehouse,
        ?InventoryMovement $costSourceMovement = null,
        array $batchQuantities = [],
    ): void {
        if (! $this->isFifo($warehouse)) {
            return;
        }

        if ($costSourceMovement !== null
            && $costSourceMovement->direction !== InventoryDirection::Out) {
            throw new DomainException('حرکت منبع برگشت باید خروجی باشد.');
        }

        if ($costSourceMovement !== null
            && (int) $costSourceMovement->product_id !== (int) $movement->product_id) {
            throw new DomainException('حرکت منبع برگشت باید متعلق به همین کالا باشد.');
        }

        $batchAssignments = $product->track_batches
            ? $movement->batchAssignments()->get()
            : collect();

        if ($batchQuantities === [] && $batchAssignments->isNotEmpty()) {
            $batchQuantities = $batchAssignments
                ->map(fn ($assignment): array => [
                    'product_batch_id' => (int) $assignment->product_batch_id,
                    'quantity' => (string) $assignment->quantity,
                ])
                ->values()
                ->all();
        }

        $sourceBatchQuantities = array_map(
            fn (array $batchQuantity): array => [
                'product_batch_id' => (int) $batchQuantity['product_batch_id'],
                'quantity' => Decimal::normalize(
                    $batchQuantity['quantity'],
                    Decimal::QUANTITY_SCALE,
                ),
            ],
            $batchQuantities,
        );

        if ($costSourceMovement !== null
            && $this->restoreFromSource(
                $movement,
                $warehouse,
                $costSourceMovement,
                $sourceBatchQuantities,
                $movement->movement_type === InventoryMovementType::SalesReturn,
            )) {
            return;
        }

        if ($batchAssignments->isEmpty()) {
            $this->createLayer(
                $movement,
                $warehouse,
                (string) $movement->quantity,
                (string) $movement->total_cost,
                null,
            );

            return;
        }

        foreach ($batchAssignments as $assignment) {
            $this->createLayer(
                $movement,
                $warehouse,
                (string) $assignment->quantity,
                (string) $assignment->total_cost,
                (int) $assignment->product_batch_id,
            );
        }
    }

    /**
     * Consume FIFO layers and return the cost of the outbound movement.
     *
     * When $batchQuantities is provided, each selected lot is consumed from
     * its own layers. This keeps lot cost and lot quantity in parity even when
     * the selected lot is not the globally oldest layer.
     *
     * @param  array<int, array{product_batch_id: int, quantity: string|int|float}>  $batchQuantities
     * @return array{
     *     total_cost: string,
     *     unit_cost: string,
     *     allocations: array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>,
     *     batch_costs: array<int, string>
     * }|null
     */
    public function consume(
        Warehouse $warehouse,
        Product $product,
        string $quantity,
        string|int|float|null $exactTotalCost = null,
        ?InventoryMovement $costSourceMovement = null,
        array $batchQuantities = [],
    ): ?array {
        if (! $this->isFifo($warehouse)) {
            return null;
        }

        if ($costSourceMovement !== null
            && $costSourceMovement->direction !== InventoryDirection::In) {
            throw new DomainException('حرکت منبع هزینه برای خروج باید ورودی باشد.');
        }

        if ($costSourceMovement !== null
            && (int) $costSourceMovement->product_id !== (int) $product->id) {
            throw new DomainException('حرکت منبع هزینه باید متعلق به همین کالا باشد.');
        }

        $batchQuantities = $this->normalizeBatchQuantities($batchQuantities, $quantity);

        if ($costSourceMovement !== null) {
            $sourceLayerIds = $costSourceMovement->costLayers()
                ->where('product_id', $product->id)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

            if ($sourceLayerIds !== []) {
                $layers = $this->openLineageLayers(
                    $sourceLayerIds,
                    $warehouse,
                    $product,
                );

                if ($layers->isEmpty()) {
                    throw new DomainException('لایهٔ هزینهٔ باز برای برگشت پیدا نشد.');
                }
            } else {
                $layers = $this->openProductLayers($warehouse, $product);
            }
        } else {
            $layers = $this->openProductLayers($warehouse, $product);
        }

        [$allocations, $remaining] = $this->takeForBatchQuantities(
            $layers,
            $batchQuantities,
            $quantity,
        );

        if (Decimal::isPositive($remaining)) {
            throw new DomainException('لایه‌های هزینهٔ کافی وجود ندارد؛ کمبود: '.$remaining.'.');
        }

        $normalTotal = $this->allocationsTotal($allocations);
        $totalCost = $exactTotalCost === null
            ? $normalTotal
            : Decimal::normalize($exactTotalCost, Decimal::MONEY_SCALE);

        if (! Decimal::isPositive($totalCost)) {
            throw new DomainException('بهای خروج انبار باید بزرگ‌تر از صفر باشد.');
        }

        if (Decimal::compare($normalTotal, $totalCost, Decimal::MONEY_SCALE) !== 0) {
            $allocations = $this->rebalanceAllocations($allocations, $normalTotal, $totalCost);
        }

        $this->assertAllocationsFitLayers($allocations);
        $this->applyAllocations($allocations);

        return [
            'total_cost' => $totalCost,
            'unit_cost' => Decimal::divide($totalCost, $quantity, Decimal::UNIT_COST_SCALE),
            'allocations' => $allocations,
            'batch_costs' => $this->batchCosts($allocations),
        ];
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>  $allocations
     */
    public function persistAllocations(InventoryMovement $movement, array $allocations): void
    {
        foreach ($allocations as $allocation) {
            InventoryMovementCostAllocation::query()->create([
                'inventory_movement_id' => $movement->id,
                'inventory_cost_layer_id' => $allocation['layer']->id,
                'quantity' => $allocation['quantity'],
                'unit_cost' => $allocation['unit_cost'],
                'total_cost' => $allocation['total_cost'],
            ]);
        }
    }

    /**
     * @return Collection<int, InventoryCostLayer>
     */
    private function openProductLayers(Warehouse $warehouse, Product $product): Collection
    {
        return InventoryCostLayer::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->where('status', 'open')
            ->where('quantity_remaining', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Collect open layers that belong to the source movement directly or
     * through a chain of reversed/transferred layers. The traversal ignores
     * warehouses so a purchase returned after an inter-warehouse round trip
     * still finds its descendants; the final query is scoped to the movement
     * warehouse.
     *
     * @param  array<int, int>  $sourceLayerIds
     * @return Collection<int, InventoryCostLayer>
     */
    private function openLineageLayers(
        array $sourceLayerIds,
        Warehouse $warehouse,
        Product $product,
    ): Collection {
        $allLayerIds = array_values(array_unique($sourceLayerIds));

        while (true) {
            $childIds = InventoryCostLayer::query()
                ->whereIn('source_layer_id', $allLayerIds)
                ->where('product_id', $product->id)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
            $newIds = array_values(array_diff($childIds, $allLayerIds));

            if ($newIds === []) {
                break;
            }

            $allLayerIds = [...$allLayerIds, ...$newIds];
        }

        return InventoryCostLayer::query()
            ->whereIn('id', $allLayerIds)
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->where('status', 'open')
            ->where('quantity_remaining', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  array<int, array{product_batch_id: string|int, quantity: string|int|float}>  $batchQuantities
     * @return array<int, array{product_batch_id: int, quantity: string}>
     */
    private function normalizeBatchQuantities(array $batchQuantities, string $quantity): array
    {
        if ($batchQuantities === []) {
            return [];
        }

        $normalized = [];
        $seen = [];
        $total = '0.000';

        foreach ($batchQuantities as $batchQuantity) {
            $batchId = (int) $batchQuantity['product_batch_id'];
            $batchQuantityValue = Decimal::normalize(
                $batchQuantity['quantity'],
                Decimal::QUANTITY_SCALE,
            );

            if ($batchId <= 0 || isset($seen[$batchId]) || ! Decimal::isPositive($batchQuantityValue)) {
                throw new DomainException('تخصیص‌های سری ساخت برای مصرف هزینه معتبر نیستند.');
            }

            $seen[$batchId] = true;
            $total = Decimal::add($total, $batchQuantityValue, Decimal::QUANTITY_SCALE);
            $normalized[] = [
                'product_batch_id' => $batchId,
                'quantity' => $batchQuantityValue,
            ];
        }

        if (Decimal::compare($total, $quantity, Decimal::QUANTITY_SCALE) !== 0) {
            throw new DomainException('جمع مقدار سری ساخت با مقدار خروج انبار برابر نیست.');
        }

        usort(
            $normalized,
            fn (array $left, array $right): int => $left['product_batch_id'] <=> $right['product_batch_id'],
        );

        return $normalized;
    }

    /**
     * @param  Collection<int, InventoryCostLayer>  $layers
     * @param  array<int, array{product_batch_id: int, quantity: string}>  $batchQuantities
     * @return array{0: array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>, 1: string}
     */
    private function takeForBatchQuantities(
        Collection $layers,
        array $batchQuantities,
        string $quantity,
    ): array {
        if ($batchQuantities === []) {
            return $this->takeFromLayers($layers, $quantity);
        }

        $allocations = [];
        $remainingTotal = $quantity;

        foreach ($batchQuantities as $batchQuantity) {
            $batchId = $batchQuantity['product_batch_id'];
            $batchLayers = $layers
                ->filter(fn (InventoryCostLayer $layer): bool => (int) $layer->product_batch_id === $batchId)
                ->values();

            [$batchAllocations, $batchRemaining] = $this->takeFromLayers(
                $batchLayers,
                $batchQuantity['quantity'],
            );

            if (Decimal::isPositive($batchRemaining)) {
                throw new DomainException(
                    'لایهٔ هزینهٔ کافی برای لات انتخاب‌شده وجود ندارد؛ کمبود: '.$batchRemaining.'.',
                );
            }

            $allocations = [...$allocations, ...$batchAllocations];
            $remainingTotal = Decimal::subtract(
                $remainingTotal,
                $batchQuantity['quantity'],
                Decimal::QUANTITY_SCALE,
            );
        }

        return [$allocations, $remainingTotal];
    }

    /**
     * @param  Collection<int, InventoryCostLayer>  $layers
     * @return array{0: array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>, 1: string}
     */
    private function takeFromLayers(Collection $layers, string $quantity): array
    {
        $remaining = $quantity;
        $allocations = [];

        foreach ($layers as $layer) {
            if (! Decimal::isPositive($remaining)) {
                break;
            }

            $take = Decimal::compare($remaining, $layer->quantity_remaining, Decimal::QUANTITY_SCALE) >= 0
                ? $layer->quantity_remaining
                : $remaining;
            $isFullLayer = Decimal::compare($take, $layer->quantity_remaining, Decimal::QUANTITY_SCALE) === 0;
            $cost = $isFullLayer
                ? $layer->value_remaining
                : Decimal::divide(
                    Decimal::multiply($take, $layer->value_remaining, 4),
                    $layer->quantity_remaining,
                    Decimal::MONEY_SCALE,
                );
            $cost = Decimal::compare($cost, $layer->value_remaining, Decimal::MONEY_SCALE) > 0
                ? $layer->value_remaining
                : $cost;

            $allocations[] = [
                'layer' => $layer,
                'quantity' => $take,
                'unit_cost' => Decimal::divide($cost, $take, Decimal::UNIT_COST_SCALE),
                'total_cost' => $cost,
            ];
            $remaining = Decimal::subtract($remaining, $take, Decimal::QUANTITY_SCALE);
        }

        return [$allocations, $remaining];
    }

    /**
     * Restore quantities to the original layers for returns and transfers.
     * Closed layers receive a new reversed layer linked to the origin.
     *
     * @param  array<int, array{product_batch_id: int, quantity: string}>  $batchQuantities
     */
    private function restoreFromSource(
        InventoryMovement $movement,
        Warehouse $warehouse,
        InventoryMovement $costSourceMovement,
        array $batchQuantities,
        bool $reverseSource,
    ): bool {
        $source = $this->sourceLayersForRestoration(
            $costSourceMovement,
            $warehouse,
            (int) $movement->product_id,
            $reverseSource,
        );

        if ($source === []) {
            if ($costSourceMovement->direction === InventoryDirection::Out
                && $costSourceMovement->costAllocations()->exists()) {
                throw new DomainException('لایهٔ هزینهٔ منبع برای برگشت پیدا نشد.');
            }

            return false;
        }

        [$selected, $remaining] = $this->takeForRestoration(
            $source,
            $batchQuantities,
            (string) $movement->quantity,
        );

        if (Decimal::isPositive($remaining)) {
            throw new DomainException('مقدار قابل برگشت به لایه‌های اصلی کافی نیست.');
        }

        $normalTotal = $this->restorationTotal($selected);
        $targetTotal = Decimal::normalize($movement->total_cost, Decimal::MONEY_SCALE);

        if (Decimal::compare($normalTotal, $targetTotal, Decimal::MONEY_SCALE) !== 0) {
            $selected = $this->rebalanceRestoration($selected, $normalTotal, $targetTotal);
        }

        usort(
            $selected,
            fn (array $left, array $right): int => $left['layer']->id <=> $right['layer']->id,
        );

        foreach ($selected as $allocation) {
            /** @var InventoryCostLayer $layer */
            $layer = $allocation['layer'];
            $quantity = $allocation['quantity'];
            $value = $allocation['total_cost'];

            if ((int) $layer->warehouse_id === (int) $warehouse->id
                && $layer->status === 'open') {
                $layer->forceFill([
                    'quantity_remaining' => Decimal::add(
                        $layer->quantity_remaining,
                        $quantity,
                        Decimal::QUANTITY_SCALE,
                    ),
                    'value_remaining' => Decimal::add(
                        $layer->value_remaining,
                        $value,
                        Decimal::MONEY_SCALE,
                    ),
                    'status' => 'open',
                ])->save();

                continue;
            }

            $this->createLayer(
                $movement,
                $warehouse,
                $quantity,
                $value,
                $layer->product_batch_id === null ? null : (int) $layer->product_batch_id,
                (int) $layer->id,
            );
        }

        return true;
    }

    /**
     * @return array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>
     */
    private function sourceLayersForRestoration(
        InventoryMovement $source,
        Warehouse $warehouse,
        int $productId,
        bool $reverseSource,
    ): array {
        if ($source->direction === InventoryDirection::Out) {
            return $source->costAllocations()
                ->with('layer')
                ->orderBy('id', $reverseSource ? 'desc' : 'asc')
                ->get()
                ->filter(fn (InventoryMovementCostAllocation $allocation): bool => $allocation->layer !== null)
                ->map(fn (InventoryMovementCostAllocation $allocation): array => [
                    'layer' => $allocation->layer,
                    'quantity' => (string) $allocation->quantity,
                    'total_cost' => (string) $allocation->total_cost,
                ])
                ->values()
                ->all();
        }

        return $source->costLayers()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $productId)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get()
            ->map(fn (InventoryCostLayer $layer): array => [
                'layer' => $layer,
                'quantity' => (string) $layer->quantity_remaining,
                'total_cost' => (string) $layer->value_remaining,
            ])
            ->filter(fn (array $allocation): bool => Decimal::isPositive($allocation['quantity']))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>  $source
     * @param  array<int, array{product_batch_id: int, quantity: string}>  $batchQuantities
     * @return array{0: array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>, 1: string}
     */
    private function takeForRestoration(
        array $source,
        array $batchQuantities,
        string $quantity,
    ): array {
        if ($batchQuantities === []) {
            return $this->takeFromRestorationRows($source, $quantity);
        }

        $selected = [];
        $remainingTotal = $quantity;

        foreach ($batchQuantities as $batchQuantity) {
            $batchRows = array_values(array_filter(
                $source,
                fn (array $row): bool => (int) $row['layer']->product_batch_id === $batchQuantity['product_batch_id'],
            ));

            [$batchSelected, $batchRemaining] = $this->takeFromRestorationRows(
                $batchRows,
                $batchQuantity['quantity'],
            );

            if (Decimal::isPositive($batchRemaining)) {
                throw new DomainException(
                    'مقدار قابل برگشت به لایهٔ لات انتخاب‌شده کافی نیست؛ کمبود: '.$batchRemaining.'.',
                );
            }

            $selected = [...$selected, ...$batchSelected];
            $remainingTotal = Decimal::subtract(
                $remainingTotal,
                $batchQuantity['quantity'],
                Decimal::QUANTITY_SCALE,
            );
        }

        return [$selected, $remainingTotal];
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>  $rows
     * @return array{0: array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>, 1: string}
     */
    private function takeFromRestorationRows(array $rows, string $quantity): array
    {
        $remaining = $quantity;
        $selected = [];

        foreach ($rows as $row) {
            if (! Decimal::isPositive($remaining)) {
                break;
            }

            $available = $row['quantity'];

            if (! Decimal::isPositive($available)) {
                continue;
            }

            $take = Decimal::compare($remaining, $available, Decimal::QUANTITY_SCALE) >= 0
                ? $available
                : $remaining;
            $cost = Decimal::compare($take, $available, Decimal::QUANTITY_SCALE) === 0
                ? $row['total_cost']
                : Decimal::multiply(
                    $take,
                    Decimal::divide($row['total_cost'], $available, Decimal::UNIT_COST_SCALE),
                    Decimal::MONEY_SCALE,
                );

            $selected[] = [
                'layer' => $row['layer'],
                'quantity' => $take,
                'total_cost' => $cost,
            ];
            $remaining = Decimal::subtract($remaining, $take, Decimal::QUANTITY_SCALE);
        }

        return [$selected, $remaining];
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>  $allocations
     */
    private function applyAllocations(array $allocations): void
    {
        foreach ($allocations as $allocation) {
            $layer = $allocation['layer'];
            $remainingQuantity = Decimal::subtract(
                $layer->quantity_remaining,
                $allocation['quantity'],
                Decimal::QUANTITY_SCALE,
            );
            $remainingValue = Decimal::subtract(
                $layer->value_remaining,
                $allocation['total_cost'],
                Decimal::MONEY_SCALE,
            );
            $isExhausted = ! Decimal::isPositive($remainingQuantity);

            $layer->forceFill([
                'quantity_remaining' => $isExhausted ? '0.000' : $remainingQuantity,
                'value_remaining' => $isExhausted ? '0.00' : $remainingValue,
                'status' => $isExhausted ? 'exhausted' : 'open',
            ])->save();
        }
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>  $allocations
     */
    private function assertAllocationsFitLayers(array $allocations): void
    {
        foreach ($allocations as $allocation) {
            $layer = $allocation['layer'];
            $isFullLayer = Decimal::compare(
                $allocation['quantity'],
                $layer->quantity_remaining,
                Decimal::QUANTITY_SCALE,
            ) === 0;

            $remainingValue = Decimal::subtract(
                $layer->value_remaining,
                $allocation['total_cost'],
                Decimal::MONEY_SCALE,
            );

            if (! Decimal::isPositive($allocation['total_cost'])
                || Decimal::compare(
                    $allocation['total_cost'],
                    $layer->value_remaining,
                    Decimal::MONEY_SCALE,
                ) > 0
                || ($isFullLayer
                    && Decimal::compare(
                        $allocation['total_cost'],
                        $layer->value_remaining,
                        Decimal::MONEY_SCALE,
                    ) !== 0)
                || (! $isFullLayer && Decimal::isZero($remainingValue))) {
                throw new DomainException('تخصیص هزینه با ارزش لایهٔ موجود سازگار نیست.');
            }
        }
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>  $allocations
     */
    private function allocationsTotal(array $allocations): string
    {
        return array_reduce(
            $allocations,
            fn (string $sum, array $allocation): string => Decimal::add(
                $sum,
                $allocation['total_cost'],
                Decimal::MONEY_SCALE,
            ),
            '0.00',
        );
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>  $allocations
     */
    private function restorationTotal(array $allocations): string
    {
        return array_reduce(
            $allocations,
            fn (string $sum, array $allocation): string => Decimal::add(
                $sum,
                $allocation['total_cost'],
                Decimal::MONEY_SCALE,
            ),
            '0.00',
        );
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>  $allocations
     * @return array<int, string>
     */
    private function batchCosts(array $allocations): array
    {
        $costs = [];

        foreach ($allocations as $allocation) {
            $batchId = $allocation['layer']->product_batch_id;

            if ($batchId === null) {
                continue;
            }

            $batchId = (int) $batchId;
            $costs[$batchId] = Decimal::add(
                $costs[$batchId] ?? '0.00',
                $allocation['total_cost'],
                Decimal::MONEY_SCALE,
            );
        }

        return $costs;
    }

    private function createLayer(
        InventoryMovement $movement,
        Warehouse $warehouse,
        string $quantity,
        string $totalCost,
        ?int $batchId,
        ?int $sourceLayerId = null,
    ): void {
        if (! Decimal::isPositive($quantity) || ! Decimal::isPositive($totalCost)) {
            throw new DomainException('لایهٔ هزینه باید مقدار و مبلغ مثبت داشته باشد.');
        }

        InventoryCostLayer::query()->create([
            'store_id' => $warehouse->store_id,
            'branch_id' => $warehouse->branch_id,
            'warehouse_id' => $warehouse->id,
            'product_id' => $movement->product_id,
            'product_batch_id' => $batchId,
            'source_movement_id' => $movement->id,
            'source_layer_id' => $sourceLayerId,
            'received_at' => $movement->movement_date->toDateString(),
            'quantity_received' => $quantity,
            'quantity_remaining' => $quantity,
            'unit_cost' => Decimal::divide($totalCost, $quantity, Decimal::UNIT_COST_SCALE),
            'value_received' => $totalCost,
            'value_remaining' => $totalCost,
            'status' => 'open',
        ]);
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>  $allocations
     * @return array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>
     */
    private function rebalanceAllocations(
        array $allocations,
        string $normalTotal,
        string $targetTotal,
    ): array {
        $cents = $this->rebalancedCents($allocations, $normalTotal, $targetTotal);
        $rebalanced = [];

        foreach (array_values($allocations) as $index => $allocation) {
            $totalCost = $this->fromCents($cents[$index]);
            $rebalanced[] = [
                'layer' => $allocation['layer'],
                'quantity' => $allocation['quantity'],
                'unit_cost' => Decimal::divide(
                    $totalCost,
                    $allocation['quantity'],
                    Decimal::UNIT_COST_SCALE,
                ),
                'total_cost' => $totalCost,
            ];
        }

        return $rebalanced;
    }

    /**
     * @param  array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>  $allocations
     * @return array<int, array{layer: InventoryCostLayer, quantity: string, total_cost: string}>
     */
    private function rebalanceRestoration(
        array $allocations,
        string $normalTotal,
        string $targetTotal,
    ): array {
        $cents = $this->rebalancedCents($allocations, $normalTotal, $targetTotal);
        $rebalanced = [];

        foreach (array_values($allocations) as $index => $allocation) {
            $rebalanced[] = [
                'layer' => $allocation['layer'],
                'quantity' => $allocation['quantity'],
                'total_cost' => $this->fromCents($cents[$index]),
            ];
        }

        return $rebalanced;
    }

    /**
     * @param  array<int, array{total_cost: string}>  $allocations
     * @return array<int, int>
     */
    private function rebalancedCents(
        array $allocations,
        string $normalTotal,
        string $targetTotal,
    ): array {
        $count = count($allocations);

        if ($count === 0) {
            return [];
        }

        $targetCents = $this->toCents($targetTotal);
        $normalCents = $this->toCents($normalTotal);

        if ($targetCents <= 0 || $normalCents <= 0) {
            throw new DomainException('توزیع هزینهٔ لایه‌ها با مبلغ حرکت سازگار نیست.');
        }

        if ($targetCents < $count) {
            throw new DomainException('مبلغ حرکت برای توزیع بین لایه‌های هزینه بسیار کوچک است.');
        }

        $cents = [];
        $remainders = [];
        $assigned = 0;

        foreach (array_values($allocations) as $index => $allocation) {
            $weight = max(1, $this->toCents($allocation['total_cost']));
            $exact = ($targetCents * $weight) / $normalCents;
            $base = max(1, (int) floor($exact));
            $base = min($base, $targetCents - ($count - $index - 1));
            $cents[$index] = $base;
            $assigned += $base;
            $remainders[$index] = $exact - floor($exact);
        }

        $left = $targetCents - $assigned;
        arsort($remainders);
        $order = array_keys($remainders);
        $cursor = 0;

        while ($left > 0) {
            $cents[$order[$cursor % $count]]++;
            $left--;
            $cursor++;
        }

        return $cents;
    }

    private function toCents(string $money): int
    {
        return (int) Decimal::multiply($money, '100', 0);
    }

    private function fromCents(int $cents): string
    {
        return Decimal::divide((string) $cents, '100', Decimal::MONEY_SCALE);
    }
}
