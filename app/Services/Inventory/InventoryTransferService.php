<?php

namespace App\Services\Inventory;

use App\Enums\DocumentType;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferItem;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DocumentNumberService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class InventoryTransferService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AccountingPeriodLockService $periods,
        private readonly DocumentNumberService $documentNumbers,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function transfer(Store $store, array $data, User $creator): InventoryTransfer
    {
        $requestPayload = $this->requestPayload($store, $data, $creator);
        $requestHash = IdempotencyHasher::hash('inventory.transfer', $requestPayload);

        try {
            return DB::transaction(function () use ($store, $data, $creator, $requestHash, $requestPayload): InventoryTransfer {
                $existing = InventoryTransfer::query()
                    ->where('idempotency_key', (string) $data['submission_token'])
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $this->assertIdempotentMatch($existing, $requestHash, $requestPayload);

                    return $existing->load([
                        'sourceWarehouse',
                        'destinationWarehouse',
                        'product',
                        'items.product',
                    ]);
                }

                $items = $this->normalizedItems($data['items']);
                $source = $this->warehouse($store, (int) $data['source_warehouse_id']);
                $destination = $this->warehouse($store, (int) $data['destination_warehouse_id']);

                if ($source->id === $destination->id) {
                    throw new DomainException('انبار مبدأ و مقصد نباید یکسان باشند.');
                }

                if ($source->branch_id !== $destination->branch_id) {
                    throw new DomainException('انتقال فعلی فقط بین انبارهای یک شعبه مجاز است.');
                }

                $context = $this->periods->lockCurrentOpenPeriod(
                    $store->id,
                    $source->branch_id,
                    (string) $data['transfer_date'],
                );
                $transfer = InventoryTransfer::query()->create([
                    'store_id' => $store->id,
                    'branch_id' => $source->branch_id,
                    'source_warehouse_id' => $source->id,
                    'destination_warehouse_id' => $destination->id,
                    'product_id' => $items[0]['product_id'],
                    'fiscal_year_id' => $context['fiscal_year']->id,
                    'accounting_period_id' => $context['period']->id,
                    'transfer_number' => $this->documentNumbers->next(
                        $store->id,
                        $source->branch_id,
                        $context['fiscal_year']->id,
                        DocumentType::InventoryTransfer,
                    ),
                    'transfer_date' => (string) $data['transfer_date'],
                    'quantity' => count($items) === 1 ? $items[0]['quantity'] : null,
                    'reference' => $data['reference'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'idempotency_key' => (string) $data['submission_token'],
                    'idempotency_request_hash' => $requestHash,
                    'created_by' => $creator->id,
                ]);
                $totalCost = '0.00';

                foreach ($items as $itemData) {
                    $item = InventoryTransferItem::query()->create([
                        'inventory_transfer_id' => $transfer->id,
                        'product_id' => $itemData['product_id'],
                        'quantity' => $itemData['quantity'],
                    ]);
                    $movements = $this->inventory->transfer(
                        sourceWarehouseId: $source->id,
                        destinationWarehouseId: $destination->id,
                        productId: $item->product_id,
                        quantity: $item->quantity,
                        movementDate: $transfer->transfer_date->toDateString(),
                        idempotencyKey: "inventory-transfer:{$transfer->id}:item:{$item->id}",
                        createdBy: $creator->id,
                        reference: $transfer->transfer_number,
                        description: 'انتقال بین انبارها',
                        source: $transfer,
                    );
                    $item->recordCostSnapshot(
                        (string) $movements['out']->unit_cost,
                        (string) $movements['out']->total_cost,
                    );
                    $totalCost = Decimal::add(
                        $totalCost,
                        $movements['out']->total_cost,
                        Decimal::MONEY_SCALE,
                    );
                }

                if ($transfer->quantity !== null) {
                    $transfer->recordCostSnapshot(
                        Decimal::divide(
                            $totalCost,
                            $transfer->quantity,
                            Decimal::UNIT_COST_SCALE,
                        ),
                        $totalCost,
                    );
                } else {
                    $transfer->recordCostSnapshot(null, $totalCost);
                }

                return $transfer->refresh()->load([
                    'sourceWarehouse',
                    'destinationWarehouse',
                    'product',
                    'items.product',
                ]);
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            $existing = InventoryTransfer::query()
                ->where('idempotency_key', (string) $data['submission_token'])
                ->first();

            if ($existing) {
                $this->assertIdempotentMatch($existing, $requestHash, $requestPayload);

                return $existing->load([
                    'sourceWarehouse',
                    'destinationWarehouse',
                    'product',
                    'items.product',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, mixed>
     */
    public function paginate(
        Store $store,
        array $filters,
        int $branchId,
        bool $includeCosts,
    ): LengthAwarePaginator {
        return InventoryTransfer::query()
            ->where('store_id', $store->id)
            ->where('branch_id', $branchId)
            ->with([
                'sourceWarehouse:id,code,name',
                'destinationWarehouse:id,code,name',
                'product:id,code,name,unit',
                'items.product:id,code,name,unit',
                'creator:id,name',
            ])
            ->when($filters['warehouse_id'] ?? null, fn ($query, $warehouseId) => $query
                ->where(fn ($query) => $query
                    ->where('source_warehouse_id', $warehouseId)
                    ->orWhere('destination_warehouse_id', $warehouseId)))
            ->orderByDesc('transfer_date')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(function (InventoryTransfer $transfer) use ($includeCosts): array {
                $row = [
                    'id' => $transfer->id,
                    'transfer_number' => $transfer->transfer_number,
                    'transfer_date' => $transfer->transfer_date->toDateString(),
                    'quantity' => $transfer->quantity === null
                        ? null
                        : Decimal::normalize($transfer->quantity, 3),
                    'item_count' => $transfer->items->count(),
                    'reference' => $transfer->reference,
                    'notes' => $transfer->notes,
                    'source_warehouse' => $transfer->sourceWarehouse->only(['id', 'code', 'name']),
                    'destination_warehouse' => $transfer->destinationWarehouse->only(['id', 'code', 'name']),
                    'product' => $transfer->product->only(['id', 'code', 'name', 'unit']),
                    'items' => $transfer->items->map(fn (InventoryTransferItem $item): array => [
                        'product' => $item->product->only(['id', 'code', 'name', 'unit']),
                        'quantity' => Decimal::normalize($item->quantity, 3),
                        'unit_cost' => $includeCosts && $item->unit_cost !== null
                            ? Decimal::normalize($item->unit_cost, 4)
                            : null,
                        'total_cost' => $includeCosts && $item->total_cost !== null
                            ? Decimal::normalize($item->total_cost, 2)
                            : null,
                    ])->values(),
                    'creator' => $transfer->creator?->name,
                ];

                if ($includeCosts) {
                    $row['unit_cost'] = $transfer->unit_cost === null
                        ? null
                        : Decimal::normalize($transfer->unit_cost, 4);
                    $row['total_cost'] = $transfer->total_cost === null
                        ? null
                        : Decimal::normalize($transfer->total_cost, 2);
                }

                return $row;
            });
    }

    private function warehouse(Store $store, int $id): Warehouse
    {
        $warehouse = Warehouse::query()
            ->whereKey($id)
            ->where('store_id', $store->id)
            ->active()
            ->first();

        if (! $warehouse) {
            throw new DomainException('انبار انتقال باید فعال و متعلق به فروشگاه باشد.');
        }

        return $warehouse;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function requestPayload(Store $store, array $data, User $creator): array
    {
        return [
            'store_id' => (int) $store->id,
            'created_by' => (int) $creator->id,
            'source_warehouse_id' => (int) ($data['source_warehouse_id'] ?? 0),
            'destination_warehouse_id' => (int) ($data['destination_warehouse_id'] ?? 0),
            'items' => $this->normalizedItems($data['items'] ?? [], validateProducts: false),
            'transfer_date' => CarbonImmutable::parse($data['transfer_date'] ?? '')->toDateString(),
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function persistedPayload(InventoryTransfer $transfer): array
    {
        return [
            'store_id' => (int) $transfer->store_id,
            'created_by' => $transfer->created_by === null ? null : (int) $transfer->created_by,
            'source_warehouse_id' => (int) $transfer->source_warehouse_id,
            'destination_warehouse_id' => (int) $transfer->destination_warehouse_id,
            'items' => $transfer->items()
                ->orderBy('product_id')
                ->get()
                ->map(fn (InventoryTransferItem $item): array => [
                    'product_id' => (int) $item->product_id,
                    'quantity' => Decimal::normalize($item->quantity, Decimal::QUANTITY_SCALE),
                ])->values()->all(),
            'transfer_date' => $transfer->transfer_date->toDateString(),
            'reference' => $transfer->reference,
            'notes' => $transfer->notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     */
    private function assertIdempotentMatch(
        InventoryTransfer $transfer,
        string $hash,
        array $requestPayload,
    ): void {
        if ($transfer->idempotency_request_hash !== null) {
            if (hash_equals($transfer->idempotency_request_hash, $hash)) {
                return;
            }
        } elseif (hash_equals(
            IdempotencyHasher::hash('inventory.transfer', $this->persistedPayload($transfer)),
            $hash,
        )) {
            return;
        }

        throw new DomainException('کلید تکرارپذیری قبلاً برای انتقال دیگری استفاده شده است.');
    }

    /**
     * @return array<int, array{product_id: int, quantity: string}>
     */
    private function normalizedItems(mixed $items, bool $validateProducts = true): array
    {
        if (! is_array($items) || $items === []) {
            throw new DomainException('انتقال باید حداقل یک کالا داشته باشد.');
        }

        $normalized = collect($items)->map(function (mixed $item) use ($validateProducts): array {
            if (! is_array($item)) {
                throw new DomainException('ردیف انتقال معتبر نیست.');
            }

            $productId = (int) ($item['product_id'] ?? 0);
            $quantity = Decimal::normalize($item['quantity'] ?? 0, 3);

            if ($validateProducts && ! Product::query()
                ->whereKey($productId)
                ->where('is_active', true)
                ->whereDoesntHave('variants')
                ->exists()) {
                throw new DomainException('کالای انتقال باید فعال و معتبر باشد.');
            }

            if (! Decimal::isPositive($quantity)) {
                throw new DomainException('مقدار انتقال باید بزرگ‌تر از صفر باشد.');
            }

            return [
                'product_id' => $productId,
                'quantity' => $quantity,
            ];
        });

        if ($normalized->pluck('product_id')->duplicates()->isNotEmpty()) {
            throw new DomainException('هر کالا فقط یک بار در انتقال قابل ثبت است.');
        }

        return $normalized->sortBy('product_id')->values()->all();
    }

    /**
     * @param  array<int, array{product_id: int, quantity: string}>  $items
     */
}
