<?php

namespace App\Services\Inventory;

use App\Enums\ValuationMethod;
use App\Models\InventoryCostLayer;
use App\Models\InventoryMovement;
use App\Models\InventoryMovementCostAllocation;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\Decimal;
use DomainException;

class InventoryCostLayerService
{
    public function isFifo(Warehouse $warehouse): bool
    {
        return $warehouse->branch?->valuation_method === ValuationMethod::Fifo;
    }

    /**
     * Create FIFO layers for an inbound movement. Batch-tracked products keep
     * their batch identity on the layer so lot reporting remains traceable.
     */
    public function recordInbound(
        InventoryMovement $movement,
        Product $product,
        Warehouse $warehouse,
    ): void {
        if (! $this->isFifo($warehouse)) {
            return;
        }

        $batchAssignments = $product->track_batches
            ? $movement->batchAssignments()->get()
            : collect();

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
                $assignment->quantity,
                $assignment->total_cost,
                (int) $assignment->product_batch_id,
            );
        }
    }

    /**
     * Consume FIFO layers and return the cost of the outbound movement.
     *
     * @return array{total_cost: string, unit_cost: string, allocations: array<int, array{layer: InventoryCostLayer, quantity: string, unit_cost: string, total_cost: string}>}
     */
    public function consume(
        Warehouse $warehouse,
        Product $product,
        string $quantity,
        string|int|float|null $exactTotalCost = null,
    ): ?array {
        if (! $this->isFifo($warehouse)) {
            return null;
        }

        $remaining = Decimal::normalize($quantity, Decimal::QUANTITY_SCALE);
        $layers = InventoryCostLayer::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->where('status', 'open')
            ->where('quantity_remaining', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($layers->isEmpty()) {
            throw new DomainException(
                'لایهٔ هزینه‌ای برای خروج این کالا وجود ندارد؛ ابتدا موجودی را با روش FIFO وارد کنید.',
            );
        }

        $available = '0.000';

        foreach ($layers as $layer) {
            $available = Decimal::add(
                $available,
                $layer->quantity_remaining,
                Decimal::QUANTITY_SCALE,
            );
        }

        if (Decimal::compare($available, $remaining, Decimal::QUANTITY_SCALE) < 0) {
            throw new DomainException(
                'لایه‌های هزینهٔ کافی وجود ندارد؛ موجودی لایه‌دار: '.$available.'.',
            );
        }

        $allocations = [];
        $normalTotal = '0.00';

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
                : Decimal::multiply($take, $layer->unit_cost, Decimal::MONEY_SCALE);
            $cost = Decimal::compare($cost, $layer->value_remaining, Decimal::MONEY_SCALE) > 0
                ? $layer->value_remaining
                : $cost;

            $allocations[] = [
                'layer' => $layer,
                'quantity' => $take,
                'unit_cost' => Decimal::divide($cost, $take, Decimal::UNIT_COST_SCALE),
                'total_cost' => $cost,
            ];
            $normalTotal = Decimal::add($normalTotal, $cost, Decimal::MONEY_SCALE);
            $remaining = Decimal::subtract($remaining, $take, Decimal::QUANTITY_SCALE);
        }

        $totalCost = $exactTotalCost === null
            ? $normalTotal
            : Decimal::normalize($exactTotalCost, Decimal::MONEY_SCALE);

        if (Decimal::compare($normalTotal, $totalCost, Decimal::MONEY_SCALE) !== 0) {
            $allocations = $this->rebalanceAllocations($allocations, $normalTotal, $totalCost);
        }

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

        return [
            'total_cost' => $totalCost,
            'unit_cost' => Decimal::divide($totalCost, $quantity, Decimal::UNIT_COST_SCALE),
            'allocations' => $allocations,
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

    private function createLayer(
        InventoryMovement $movement,
        Warehouse $warehouse,
        string $quantity,
        string $totalCost,
        ?int $batchId,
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
        if ($allocations === []) {
            return [];
        }

        $remainingTarget = $targetTotal;

        foreach ($allocations as $index => &$allocation) {
            if ($index === count($allocations) - 1) {
                $allocation['total_cost'] = $remainingTarget;
            } else {
                $allocation['total_cost'] = Decimal::divide(
                    Decimal::multiply(
                        Decimal::normalize($targetTotal, Decimal::MONEY_SCALE),
                        Decimal::normalize($allocation['total_cost'], Decimal::MONEY_SCALE),
                        4,
                    ),
                    $normalTotal,
                    Decimal::MONEY_SCALE,
                );
                $remainingTarget = Decimal::subtract(
                    $remainingTarget,
                    $allocation['total_cost'],
                    Decimal::MONEY_SCALE,
                );
            }

            $allocation['unit_cost'] = Decimal::divide(
                $allocation['total_cost'],
                $allocation['quantity'],
                Decimal::UNIT_COST_SCALE,
            );
        }

        unset($allocation);

        return $allocations;
    }
}
