<?php

namespace App\Services\Inventory;

use App\Enums\InventoryReservationStatus;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\Decimal;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class InventoryReservationService
{
    /**
     * Rebuild the active reservations of a draft sales document.
     */
    public function sync(
        Invoice $invoice,
        int $warehouseId,
        ?int $createdBy = null,
        bool $allowShortage = false,
    ): void {
        if (! in_array($invoice->type, [InvoiceType::Sales, InvoiceType::Quotation], true)) {
            throw new DomainException('رزرو موجودی فقط برای اسناد فروش یا پیش‌فاکتور مجاز است.');
        }

        if ($invoice->status !== InvoiceStatus::Draft) {
            throw new DomainException('رزرو موجودی فقط برای سند پیش‌نویس قابل تغییر است.');
        }

        DB::transaction(function () use ($invoice, $warehouseId, $createdBy, $allowShortage): void {
            $warehouse = Warehouse::query()
                ->whereKey($warehouseId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $warehouse->is_active) {
                throw new DomainException('انبار رزرو غیرفعال است.');
            }

            if ((int) $warehouse->store_id !== (int) $invoice->store_id
                || (int) $warehouse->branch_id !== (int) $invoice->branch_id) {
                throw new DomainException('انبار رزرو باید متعلق به فروشگاه و شعبهٔ سند باشد.');
            }

            $this->releaseForSource($invoice);
            $invoice->loadMissing('items');
            $quantities = [];
            $products = [];

            foreach ($invoice->items as $item) {
                $product = Product::query()->find($item->product_id);

                if ($product === null || ! $product->isStockItem()) {
                    continue;
                }

                $productId = (int) $product->id;
                $products[$productId] = $product;
                $quantities[$productId] = Decimal::add(
                    $quantities[$productId] ?? '0.000',
                    $item->base_quantity ?? $item->quantity,
                    Decimal::QUANTITY_SCALE,
                );
            }

            foreach ($quantities as $productId => $quantity) {
                if (! Decimal::isPositive($quantity)) {
                    continue;
                }

                $balance = InventoryBalance::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();
                $onHand = Decimal::normalize(
                    $balance === null ? '0' : $balance->quantity,
                    Decimal::QUANTITY_SCALE,
                );
                $reserved = $this->activeQuantity($warehouse->id, $productId, $invoice);
                $available = Decimal::subtract($onHand, $reserved, Decimal::QUANTITY_SCALE);

                if (! $allowShortage
                    && Decimal::compare($available, $quantity, Decimal::QUANTITY_SCALE) < 0) {
                    $product = $products[$productId];

                    throw new DomainException(
                        "موجودی قابل رزرو «{$product->name}» کافی نیست؛ قابل رزرو: "
                        ."{$available}، درخواستی: {$quantity}.",
                    );
                }

                InventoryReservation::query()->create([
                    'store_id' => $warehouse->store_id,
                    'branch_id' => $warehouse->branch_id,
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $productId,
                    'source_type' => $invoice->getMorphClass(),
                    'source_id' => $invoice->id,
                    'quantity' => $quantity,
                    'status' => InventoryReservationStatus::Active,
                    'created_by' => $createdBy ?? $invoice->created_by,
                ]);
            }
        }, attempts: 3);
    }

    /**
     * @return array<int, string> product_id => shortage quantity
     */
    public function shortagesFor(Invoice $invoice, int $warehouseId): array
    {
        $invoice->loadMissing('items');
        $quantities = [];

        foreach ($invoice->items as $item) {
            $product = Product::query()->find($item->product_id);

            if ($product === null || ! $product->isStockItem()) {
                continue;
            }

            $productId = (int) $product->id;
            $quantities[$productId] = Decimal::add(
                $quantities[$productId] ?? '0.000',
                $item->base_quantity ?? $item->quantity,
                Decimal::QUANTITY_SCALE,
            );
        }

        $shortages = [];

        foreach ($quantities as $productId => $quantity) {
            $available = $this->availableQuantity($warehouseId, $productId, $invoice);
            $usable = Decimal::compare($available, '0', Decimal::QUANTITY_SCALE) > 0
                ? $available
                : '0.000';
            $shortage = Decimal::subtract($quantity, $usable, Decimal::QUANTITY_SCALE);

            if (Decimal::isPositive($shortage)) {
                $shortages[$productId] = $shortage;
            }
        }

        return $shortages;
    }

    public function releaseForSource(Model $source): void
    {
        InventoryReservation::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', InventoryReservationStatus::Active)
            ->update(['status' => InventoryReservationStatus::Released, 'updated_at' => now()]);
    }

    public function consumeForSource(Model $source): void
    {
        InventoryReservation::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', InventoryReservationStatus::Active)
            ->update(['status' => InventoryReservationStatus::Consumed, 'updated_at' => now()]);
    }

    public function reassignSource(Model $from, Model $to): void
    {
        InventoryReservation::query()
            ->where('source_type', $from->getMorphClass())
            ->where('source_id', $from->getKey())
            ->where('status', InventoryReservationStatus::Active)
            ->update([
                'source_type' => $to->getMorphClass(),
                'source_id' => $to->getKey(),
                'updated_at' => now(),
            ]);
    }

    public function activeQuantity(int $warehouseId, int $productId, ?Model $excludeSource = null): string
    {
        $query = InventoryReservation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('status', InventoryReservationStatus::Active);

        if ($excludeSource !== null) {
            $query->where(function ($query) use ($excludeSource): void {
                $query->where('source_type', '!=', $excludeSource->getMorphClass())
                    ->orWhere('source_id', '!=', $excludeSource->getKey());
            });
        }

        return Decimal::normalize($query->sum('quantity'), Decimal::QUANTITY_SCALE);
    }

    public function availableQuantity(int $warehouseId, int $productId, ?Model $excludeSource = null): string
    {
        $onHand = InventoryBalance::query()
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->value('quantity');

        return Decimal::subtract(
            Decimal::normalize($onHand ?? '0', Decimal::QUANTITY_SCALE),
            $this->activeQuantity($warehouseId, $productId, $excludeSource),
            Decimal::QUANTITY_SCALE,
        );
    }

    public function hasActiveForSource(Model $source): bool
    {
        return InventoryReservation::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', InventoryReservationStatus::Active)
            ->exists();
    }

    public function activeWarehouseForSource(Model $source): ?int
    {
        $warehouseId = InventoryReservation::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', InventoryReservationStatus::Active)
            ->value('warehouse_id');

        return $warehouseId === null ? null : (int) $warehouseId;
    }
}
