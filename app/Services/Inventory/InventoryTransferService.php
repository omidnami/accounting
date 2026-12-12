<?php

namespace App\Services\Inventory;

use App\Enums\BranchOpeningStatus;
use App\Enums\BranchStatus;
use App\Enums\DocumentType;
use App\Enums\InventoryDirection;
use App\Enums\InventoryMovementType;
use App\Enums\ProductSerialStatus;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferDiscrepancy;
use App\Models\InventoryTransferItem;
use App\Models\InventoryTransferReceipt;
use App\Models\InventoryTransferReceiptItem;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DimensionService;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\SettingService;
use App\Services\Audit\AuditLogService;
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
        private readonly PostingService $posting,
        private readonly DimensionService $dimensions,
        private readonly SettingService $settings,
        private readonly AuditLogService $audit,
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

                    return $this->detailModel($existing);
                }

                $items = $this->normalizedItems($data['items']);
                $source = $this->warehouse($store, (int) $data['source_warehouse_id']);
                $destination = $this->warehouse($store, (int) $data['destination_warehouse_id']);

                if ($source->id === $destination->id) {
                    throw new DomainException('انبار مبدأ و مقصد نباید یکسان باشند.');
                }

                $sourceBranch = Branch::query()->findOrFail($source->branch_id);
                $destinationBranch = Branch::query()->findOrFail($destination->branch_id);

                $sourceReady = $sourceBranch->is_active
                    && $sourceBranch->lifecycle_status === BranchStatus::Active
                    && $sourceBranch->opening_status !== BranchOpeningStatus::Pending;
                $destinationReady = $destinationBranch->is_active
                    && $destinationBranch->lifecycle_status === BranchStatus::Active
                    && $destinationBranch->opening_status !== BranchOpeningStatus::Pending;

                if (! $sourceReady || ! $destinationReady) {
                    throw new DomainException('شعبهٔ مبدأ و مقصد انتقال باید فعال و آمادهٔ عملیات باشد.');
                }

                return $sourceBranch->id === $destinationBranch->id
                    ? $this->completeSameBranchTransfer(
                        $store,
                        $data,
                        $creator,
                        $requestHash,
                        $items,
                        $source,
                        $destination,
                    )
                    : $this->dispatchCrossBranchTransfer(
                        $store,
                        $data,
                        $creator,
                        $requestHash,
                        $items,
                        $source,
                        $destination,
                        $sourceBranch,
                        $destinationBranch,
                    );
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

                return $this->detailModel($existing);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{product_id: int, quantity: string}>  $items
     */
    private function completeSameBranchTransfer(
        Store $store,
        array $data,
        User $creator,
        string $requestHash,
        array $items,
        Warehouse $source,
        Warehouse $destination,
    ): InventoryTransfer {
        $context = $this->periods->lockCurrentOpenPeriod(
            $store->id,
            $source->branch_id,
            (string) $data['transfer_date'],
        );
        $transfer = InventoryTransfer::query()->create([
            'store_id' => $store->id,
            'branch_id' => $source->branch_id,
            'destination_branch_id' => $source->branch_id,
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
            'status' => 'posted',
            'transfer_date' => (string) $data['transfer_date'],
            'quantity' => count($items) === 1 ? $items[0]['quantity'] : null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'dispatched_at' => now(),
            'dispatched_by' => $creator->id,
            'received_at' => now(),
            'received_by' => $creator->id,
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
            $item->linkSourceMovement($movements['out']);
            $item->recordCostSnapshot(
                (string) $movements['out']->unit_cost,
                (string) $movements['out']->total_cost,
            );
            $item->recordReceived((string) $item->quantity, (string) $item->total_cost);
            $totalCost = Decimal::add($totalCost, $movements['out']->total_cost, 2);
        }

        if ($transfer->quantity !== null) {
            $transfer->recordCostSnapshot(
                Decimal::divide($totalCost, $transfer->quantity, 4),
                $totalCost,
            );
        } else {
            $transfer->recordCostSnapshot(null, $totalCost);
        }

        $this->audit->record(
            'inventory_transfer_completed',
            $transfer,
            [],
            $this->auditSnapshot($transfer),
            "انتقال انبار {$transfer->transfer_number}",
        );

        return $this->detailModel($transfer->refresh());
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{product_id: int, quantity: string}>  $items
     */
    private function dispatchCrossBranchTransfer(
        Store $store,
        array $data,
        User $creator,
        string $requestHash,
        array $items,
        Warehouse $source,
        Warehouse $destination,
        Branch $sourceBranch,
        Branch $destinationBranch,
    ): InventoryTransfer {
        $context = $this->periods->lockCurrentOpenPeriod(
            $store->id,
            $source->branch_id,
            (string) $data['transfer_date'],
        );
        $transfer = InventoryTransfer::query()->create([
            'store_id' => $store->id,
            'branch_id' => $source->branch_id,
            'destination_branch_id' => $destination->branch_id,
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
            'status' => 'in_transit',
            'transfer_date' => (string) $data['transfer_date'],
            'quantity' => count($items) === 1 ? $items[0]['quantity'] : null,
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'dispatched_at' => now(),
            'dispatched_by' => $creator->id,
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
            $movement = $this->inventory->issue(
                warehouseId: $source->id,
                productId: $item->product_id,
                quantity: $item->quantity,
                movementDate: $transfer->transfer_date->toDateString(),
                idempotencyKey: "inventory-transfer:{$transfer->id}:dispatch:item:{$item->id}",
                movementType: InventoryMovementType::Transfer,
                source: $transfer,
                createdBy: $creator->id,
                reference: $transfer->transfer_number,
                description: 'ارسال انتقال بین شعب',
            );
            $item->linkSourceMovement($movement);
            $item->recordCostSnapshot((string) $movement->unit_cost, (string) $movement->total_cost);

            if ($item->product->track_serials) {
                ProductSerial::query()
                    ->whereIn(
                        'id',
                        $movement->serialAssignments()->pluck('product_serial_id'),
                    )
                    ->update([
                        'status' => ProductSerialStatus::InTransit,
                        'warehouse_id' => null,
                    ]);
            }

            $totalCost = Decimal::add($totalCost, $movement->total_cost, 2);
        }

        if ($transfer->quantity !== null) {
            $transfer->recordCostSnapshot(
                Decimal::divide($totalCost, $transfer->quantity, 4),
                $totalCost,
            );
        } else {
            $transfer->recordCostSnapshot(null, $totalCost);
        }

        $entry = $this->postDispatchEntry(
            $store,
            $source,
            $sourceBranch,
            $transfer,
            $context['fiscal_year']->id,
            $context['period']->id,
            $totalCost,
            $creator,
        );
        $transfer->recordDispatch($entry, $creator);
        $this->audit->record(
            'inventory_transfer_dispatched',
            $transfer,
            [],
            $this->auditSnapshot($transfer) + [
                'journal_entry_id' => $entry->id,
            ],
            "ارسال انتقال بین شعب {$transfer->transfer_number}",
        );

        return $this->detailModel($transfer->refresh());
    }

    private function postDispatchEntry(
        Store $store,
        Warehouse $source,
        Branch $sourceBranch,
        InventoryTransfer $transfer,
        int $fiscalYearId,
        int $periodId,
        string $totalCost,
        User $creator,
    ): JournalEntry {
        $branchDimension = $this->dimensions->branchValue($store, $sourceBranch);

        return $this->posting->post([
            'store_id' => $store->id,
            'branch_id' => $sourceBranch->id,
            'fiscal_year_id' => $fiscalYearId,
            'accounting_period_id' => $periodId,
            'entry_date' => $transfer->transfer_date->toDateString(),
            'description' => "ارسال انتقال بین شعب {$transfer->transfer_number}",
            'source_type' => $transfer->getMorphClass(),
            'source_id' => $transfer->id,
            'warehouse_id' => $source->id,
            'created_by' => $creator->id,
        ], [
            [
                'account_id' => $this->settings->defaultAccountId('goods_in_transit', $store->id),
                'debit' => $totalCost,
                'credit' => '0.00',
                'description' => 'کالای در راه بین شعب',
                'dimensions' => [[
                    'dimension_type_id' => $branchDimension->dimension_type_id,
                    'dimension_value_id' => $branchDimension->id,
                ]],
            ],
            [
                'account_id' => $this->settings->defaultAccountId('inventory', $store->id),
                'debit' => '0.00',
                'credit' => $totalCost,
                'description' => 'کاهش موجودی شعبهٔ مبدأ',
            ],
        ], $creator);
    }

    /**
     * @param  array<int, array{transfer_item_id: int|string, quantity: string|int|float}>  $items
     */
    public function receive(
        InventoryTransfer $transfer,
        array $items,
        string $receiptDate,
        User $receiver,
        string $idempotencyKey,
        ?string $notes = null,
    ): InventoryTransfer {
        $receiptDate = CarbonImmutable::parse($receiptDate)->toDateString();
        $items = $this->normalizedReceiptItems($items);
        $payload = [
            'transfer_id' => (int) $transfer->id,
            'receipt_date' => $receiptDate,
            'items' => $items,
            'notes' => $notes,
            'received_by' => (int) $receiver->id,
        ];
        $hash = IdempotencyHasher::hash('inventory.transfer.receive', $payload);

        try {
            return DB::transaction(function () use (
                $transfer,
                $items,
                $receiptDate,
                $receiver,
                $idempotencyKey,
                $notes,
                $hash,
            ): InventoryTransfer {
                $existing = InventoryTransferReceipt::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    if ((int) $existing->inventory_transfer_id !== (int) $transfer->id
                        || ! hash_equals($existing->idempotency_request_hash, $hash)) {
                        throw new DomainException('کلید تکرارپذیری قبلاً برای دریافت دیگری استفاده شده است.');
                    }

                    return $this->detailModel($transfer->refresh());
                }

                $locked = InventoryTransfer::query()
                    ->whereKey($transfer->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! in_array($locked->status, ['in_transit', 'partially_received'], true)) {
                    throw new DomainException('این انتقال در وضعیت قابل دریافت نیست.');
                }

                if ($receiptDate < $locked->transfer_date->toDateString()) {
                    throw new DomainException('تاریخ دریافت نمی‌تواند قبل از تاریخ ارسال باشد.');
                }

                $store = Store::query()->findOrFail($locked->store_id);
                $destinationBranch = Branch::query()->findOrFail($locked->destination_branch_id);
                $destination = Warehouse::query()
                    ->whereKey($locked->destination_warehouse_id)
                    ->where('store_id', $store->id)
                    ->where('branch_id', $destinationBranch->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (! $destinationBranch->is_active || ! $destination) {
                    throw new DomainException('شعبه یا انبار مقصد برای دریافت فعال نیست.');
                }

                $context = $this->periods->lockCurrentOpenPeriod(
                    $store->id,
                    $destinationBranch->id,
                    $receiptDate,
                );
                $lineItems = $locked->items()->with('product')->get()->keyBy('id');
                $computed = [];
                $receiptQuantity = '0.000';
                $receiptCost = '0.00';

                foreach ($items as $requested) {
                    $item = $lineItems->get($requested['transfer_item_id']);

                    if (! $item) {
                        throw new DomainException('ردیف انتقال انتخاب‌شده معتبر نیست.');
                    }

                    $remainingQuantity = $item->remainingQuantity();
                    $remainingCost = $item->remainingCost();
                    $quantity = $requested['quantity'];

                    if (! Decimal::isPositive($quantity)
                        || Decimal::compare($quantity, $remainingQuantity, 3) > 0) {
                        throw new DomainException('مقدار دریافت بیش از مقدار باقی‌ماندهٔ انتقال است.');
                    }

                    $isTracked = $item->product->track_batches || $item->product->track_serials;

                    if ($isTracked
                        && Decimal::compare($quantity, $remainingQuantity, 3) !== 0) {
                        throw new DomainException(
                            'برای کالای لات/سریال‌دار، تحویل باید به‌صورت کامل انجام شود.',
                        );
                    }

                    $cost = Decimal::compare($quantity, $remainingQuantity, 3) === 0
                        ? $remainingCost
                        : Decimal::divide(
                            Decimal::multiply($quantity, $remainingCost, 4),
                            $remainingQuantity,
                            2,
                        );
                    $computed[] = [
                        'item' => $item,
                        'quantity' => $quantity,
                        'total_cost' => $cost,
                        'remaining_quantity' => $remainingQuantity,
                    ];
                    $receiptQuantity = Decimal::add($receiptQuantity, $quantity, 3);
                    $receiptCost = Decimal::add($receiptCost, $cost, 2);
                }

                $receipt = InventoryTransferReceipt::query()->create([
                    'inventory_transfer_id' => $locked->id,
                    'receipt_date' => $receiptDate,
                    'quantity' => $receiptQuantity,
                    'total_cost' => $receiptCost,
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_request_hash' => $hash,
                    'received_by' => $receiver->id,
                    'notes' => $notes,
                ]);

                foreach ($computed as $line) {
                    /** @var InventoryTransferItem $item */
                    $item = $line['item'];
                    $quantity = $line['quantity'];
                    $cost = $line['total_cost'];
                    $sourceMovement = $item->source_movement_id === null
                        ? null
                        : InventoryMovement::query()->find($item->source_movement_id);
                    $isFullFirstReceipt = $sourceMovement !== null
                        && Decimal::isZero($item->received_quantity)
                        && Decimal::compare($quantity, $line['remaining_quantity'], 3) === 0;
                    $batchAllocations = [];
                    $serialIds = [];

                    if ($isFullFirstReceipt && $item->product->track_batches) {
                        $batchAllocations = $sourceMovement->batchAssignments()
                            ->get()
                            ->map(fn ($assignment): array => [
                                'product_batch_id' => (int) $assignment->product_batch_id,
                                'quantity' => (string) $assignment->quantity,
                                'unit_cost' => (string) $assignment->unit_cost,
                                'total_cost' => (string) $assignment->total_cost,
                            ])
                            ->all();
                    }

                    if ($isFullFirstReceipt && $item->product->track_serials) {
                        $serialIds = $sourceMovement->serialAssignments()
                            ->pluck('product_serial_id')
                            ->map(fn ($id): int => (int) $id)
                            ->all();
                    }

                    $movement = $this->inventory->receive(
                        warehouseId: $destination->id,
                        productId: (int) $item->product_id,
                        quantity: $quantity,
                        unitCost: Decimal::divide($cost, $quantity, 4),
                        movementDate: $receiptDate,
                        idempotencyKey: "inventory-transfer:{$locked->id}:receive:{$receipt->id}:item:{$item->id}",
                        movementType: InventoryMovementType::Transfer,
                        source: $receipt,
                        createdBy: $receiver->id,
                        reference: $locked->transfer_number,
                        description: 'دریافت انتقال بین شعب',
                        exactTotalCost: $cost,
                        serialIds: $serialIds,
                        batchAllocations: $batchAllocations,
                        costSourceMovement: $isFullFirstReceipt ? $sourceMovement : null,
                    );
                    $item->recordReceived($quantity, $cost);
                    InventoryTransferReceiptItem::query()->create([
                        'inventory_transfer_receipt_id' => $receipt->id,
                        'inventory_transfer_item_id' => $item->id,
                        'quantity' => $quantity,
                        'unit_cost' => (string) $movement->unit_cost,
                        'total_cost' => $cost,
                    ]);
                }

                $entry = $this->postReceiveEntry(
                    $store,
                    $destination,
                    $destinationBranch,
                    $locked,
                    $receipt,
                    $context['fiscal_year']->id,
                    $context['period']->id,
                    $receiptCost,
                    $receiver,
                );
                $receipt->update(['journal_entry_id' => $entry->id]);
                $locked->recordReceipt($receiver);
                $this->audit->record(
                    'inventory_transfer_received',
                    $receipt,
                    [],
                    [
                        'transfer_id' => $locked->id,
                        'receipt_date' => $receipt->receipt_date->toDateString(),
                        'quantity' => (string) $receipt->quantity,
                        'total_cost' => (string) $receipt->total_cost,
                        'status' => $locked->status,
                        'journal_entry_id' => $entry->id,
                    ],
                    "دریافت انتقال بین شعب {$locked->transfer_number}",
                );

                return $this->detailModel($locked->refresh());
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            $existing = InventoryTransferReceipt::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing
                && (int) $existing->inventory_transfer_id === (int) $transfer->id
                && hash_equals($existing->idempotency_request_hash, $hash)) {
                return $this->detailModel($transfer->refresh());
            }

            throw $exception;
        }
    }

    private function postReceiveEntry(
        Store $store,
        Warehouse $destination,
        Branch $destinationBranch,
        InventoryTransfer $transfer,
        InventoryTransferReceipt $receipt,
        int $fiscalYearId,
        int $periodId,
        string $totalCost,
        User $receiver,
    ): JournalEntry {
        $sourceBranch = Branch::query()->findOrFail($transfer->branch_id);
        $branchDimension = $this->dimensions->branchValue($store, $sourceBranch);

        return $this->posting->post([
            'store_id' => $store->id,
            'branch_id' => $destinationBranch->id,
            'fiscal_year_id' => $fiscalYearId,
            'accounting_period_id' => $periodId,
            'entry_date' => CarbonImmutable::parse($receipt->receipt_date)->toDateString(),
            'description' => "دریافت انتقال بین شعب {$transfer->transfer_number}",
            'source_type' => $receipt->getMorphClass(),
            'source_id' => $receipt->id,
            'warehouse_id' => $destination->id,
            'created_by' => $receiver->id,
        ], [
            [
                'account_id' => $this->settings->defaultAccountId('inventory', $store->id),
                'debit' => $totalCost,
                'credit' => '0.00',
                'description' => 'افزایش موجودی شعبهٔ مقصد',
            ],
            [
                'account_id' => $this->settings->defaultAccountId('goods_in_transit', $store->id),
                'debit' => '0.00',
                'credit' => $totalCost,
                'description' => 'کاهش کالای در راه بین شعب',
                'dimensions' => [[
                    'dimension_type_id' => $branchDimension->dimension_type_id,
                    'dimension_value_id' => $branchDimension->id,
                ]],
            ],
        ], $receiver);
    }

    public function recordDiscrepancy(
        InventoryTransfer $transfer,
        string $date,
        string $reason,
        User $actor,
    ): InventoryTransfer {
        if (! $actor->canManageStoreSettings()) {
            throw new DomainException('ثبت مغایرت نیازمند تأیید مدیر است.');
        }

        $reason = trim($reason);
        $date = CarbonImmutable::parse($date)->toDateString();

        if (mb_strlen($reason) < 10) {
            throw new DomainException('دلیل مغایرت باید حداقل ۱۰ نویسه باشد.');
        }

        return DB::transaction(function () use ($transfer, $date, $reason, $actor): InventoryTransfer {
            $locked = InventoryTransfer::query()
                ->whereKey($transfer->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'discrepancy') {
                return $this->detailModel($locked->refresh());
            }

            if (! in_array($locked->status, ['in_transit', 'partially_received'], true)) {
                throw new DomainException('ثبت مغایرت برای این انتقال مجاز نیست.');
            }

            if ($date < $locked->transfer_date->toDateString()) {
                throw new DomainException('تاریخ مغایرت نمی‌تواند قبل از تاریخ ارسال باشد.');
            }

            $store = Store::query()->findOrFail($locked->store_id);
            $sourceBranch = Branch::query()->findOrFail($locked->branch_id);
            $source = Warehouse::query()->findOrFail($locked->source_warehouse_id);
            $context = $this->periods->lockCurrentOpenPeriod(
                $store->id,
                $sourceBranch->id,
                $date,
            );
            $items = $locked->items()->get();
            $discrepancies = [];
            $totalQuantity = '0.000';
            $totalCost = '0.00';

            foreach ($items as $item) {
                $remainingQuantity = $item->remainingQuantity();
                $remainingCost = $item->remainingCost();

                if (! Decimal::isPositive($remainingQuantity)) {
                    continue;
                }

                $discrepancies[] = [
                    'item' => $item,
                    'quantity' => $remainingQuantity,
                    'total_cost' => $remainingCost,
                ];
                $totalQuantity = Decimal::add($totalQuantity, $remainingQuantity, 3);
                $totalCost = Decimal::add($totalCost, $remainingCost, 2);
            }

            if ($discrepancies === []) {
                throw new DomainException('مقدار باقی‌مانده‌ای برای ثبت مغایرت وجود ندارد.');
            }

            $createdDiscrepancies = [];

            foreach ($discrepancies as $row) {
                /** @var InventoryTransferItem $item */
                $item = $row['item'];
                $createdDiscrepancies[] = [
                    'row' => InventoryTransferDiscrepancy::query()->create([
                        'inventory_transfer_id' => $locked->id,
                        'inventory_transfer_item_id' => $item->id,
                        'quantity' => $row['quantity'],
                        'total_cost' => $row['total_cost'],
                        'reason' => $reason,
                        'approved_by' => $actor->id,
                        'approved_at' => now(),
                    ]),
                    'item' => $item,
                    'quantity' => $row['quantity'],
                    'total_cost' => $row['total_cost'],
                ];
            }

            $entry = $totalCost === '0.00'
                ? null
                : $this->postDiscrepancyEntry(
                    $store,
                    $source,
                    $sourceBranch,
                    $createdDiscrepancies[0]['row'],
                    $context['fiscal_year']->id,
                    $context['period']->id,
                    $totalCost,
                    $reason,
                    $actor,
                    $date,
                );

            foreach ($createdDiscrepancies as $created) {
                /** @var InventoryTransferItem $item */
                $item = $created['item'];
                $item->recordDiscrepancy($created['quantity'], $created['total_cost']);

                if ($item->source_movement_id !== null) {
                    $serialIds = InventoryMovement::query()
                        ->find($item->source_movement_id)
                        ?->serialAssignments()
                        ->pluck('product_serial_id')
                        ->all() ?? [];

                    if ($serialIds !== []) {
                        ProductSerial::query()
                            ->whereIn('id', $serialIds)
                            ->update([
                                'status' => ProductSerialStatus::Void,
                                'warehouse_id' => null,
                            ]);
                    }
                }

                if ($entry !== null) {
                    $created['row']->update(['journal_entry_id' => $entry->id]);
                }
            }

            $locked->recordDiscrepancy($actor);
            $this->audit->record(
                'inventory_transfer_discrepancy_recorded',
                $locked,
                [],
                [
                    'quantity' => $totalQuantity,
                    'total_cost' => $totalCost,
                    'reason' => $reason,
                    'journal_entry_id' => $entry?->id,
                ],
                "ثبت مغایرت انتقال بین شعب {$locked->transfer_number}",
            );

            return $this->detailModel($locked->refresh());
        }, attempts: 3);
    }

    public function requestReversal(
        InventoryTransfer $transfer,
        Branch $activeBranch,
        string $reason,
        User $actor,
    ): InventoryTransfer {
        if (! $actor->canManageStoreSettings()) {
            throw new DomainException('ابطال انتقال بین شعب نیازمند تأیید مدیر است.');
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw new DomainException('دلیل ابطال انتقال باید حداقل ۱۰ نویسه باشد.');
        }

        return DB::transaction(function () use ($transfer, $activeBranch, $reason, $actor): InventoryTransfer {
            $locked = InventoryTransfer::query()
                ->whereKey($transfer->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'reversed') {
                return $this->detailModel($locked->refresh());
            }

            if (! in_array($locked->status, ['in_transit', 'partially_received', 'received'], true)) {
                throw new DomainException('ابطال این انتقال در وضعیت فعلی مجاز نیست.');
            }

            $sourceBranchId = (int) $locked->branch_id;
            $destinationBranchId = (int) $locked->destination_branch_id;

            if (! in_array((int) $activeBranch->id, [$sourceBranchId, $destinationBranchId], true)) {
                throw new DomainException('تأیید ابطال باید از شعبهٔ مبدأ یا مقصد ثبت شود.');
            }

            if ($locked->reversal_reason !== null && $locked->reversal_reason !== $reason) {
                throw new DomainException('دلیل ابطال با درخواست قبلی این انتقال یکسان نیست.');
            }

            if ($locked->reversal_requested_at === null) {
                $locked->recordReversalRequest($reason, $actor);
            }

            $side = (int) $activeBranch->id === $sourceBranchId ? 'source' : 'destination';
            $approvedAt = $locked->getAttribute("reversal_{$side}_approved_at");

            if ($approvedAt === null) {
                $locked->approveReversal($side, $actor);
                $this->audit->record(
                    'inventory_transfer_reversal_approved',
                    $locked,
                    [],
                    [
                        'side' => $side,
                        'reason' => $reason,
                        'approved_by' => $actor->id,
                    ],
                    "تأیید ابطال انتقال بین شعب {$locked->transfer_number} از سمت {$side}",
                );
            }

            $locked->refresh();

            if ($locked->reversal_source_approved_at !== null
                && $locked->reversal_destination_approved_at !== null) {
                $this->executeReversal($locked, $actor);
            }

            return $this->detailModel($locked->refresh());
        }, attempts: 3);
    }

    private function executeReversal(InventoryTransfer $transfer, User $actor): void
    {
        $this->assertReversalChronology($transfer);
        $oldStatus = $transfer->status;
        $source = Warehouse::query()->findOrFail($transfer->source_warehouse_id);
        $receipts = $transfer->receipts()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($receipts as $receipt) {
            $movements = InventoryMovement::query()
                ->where('source_type', $receipt->getMorphClass())
                ->where('source_id', $receipt->id)
                ->where('direction', InventoryDirection::In)
                ->where('movement_type', InventoryMovementType::Transfer)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($movements as $movement) {
                $batchAllocations = $movement->batchAssignments()
                    ->get()
                    ->map(fn ($assignment): array => [
                        'product_batch_id' => (int) $assignment->product_batch_id,
                        'quantity' => (string) $assignment->quantity,
                        'unit_cost' => (string) $assignment->unit_cost,
                        'total_cost' => (string) $assignment->total_cost,
                    ])
                    ->all();
                $serialIds = $movement->serialAssignments()
                    ->pluck('product_serial_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();

                $this->inventory->issue(
                    warehouseId: (int) $movement->warehouse_id,
                    productId: (int) $movement->product_id,
                    quantity: (string) $movement->quantity,
                    movementDate: $movement->movement_date->toDateString(),
                    idempotencyKey: "inventory-transfer:{$transfer->id}:reversal:receipt:{$receipt->id}:movement:{$movement->id}",
                    movementType: InventoryMovementType::Transfer,
                    source: $transfer,
                    createdBy: $actor->id,
                    reference: $transfer->transfer_number,
                    description: 'برگشت موجودی دریافت‌شده در ابطال انتقال بین شعب',
                    serialIds: $serialIds,
                    batchAllocations: $batchAllocations,
                    exactTotalCost: (string) $movement->total_cost,
                    costSourceMovement: $movement,
                );
            }

            if ($receipt->journal_entry_id !== null) {
                $receiptEntry = JournalEntry::query()->find($receipt->journal_entry_id);

                if ($receiptEntry !== null && ! $receiptEntry->reversal()->exists()) {
                    $this->posting->postReversal($receiptEntry, $actor, [
                        'description' => "ابطال دریافت انتقال بین شعب {$transfer->transfer_number}",
                    ]);
                }
            }
        }

        $items = $transfer->items()
            ->with('sourceMovement')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($items as $item) {
            $sourceMovement = $item->sourceMovement;

            if ($sourceMovement === null) {
                throw new DomainException('حرکت مبدأ برای ابطال انتقال پیدا نشد.');
            }

            $batchAllocations = $sourceMovement->batchAssignments()
                ->get()
                ->map(fn ($assignment): array => [
                    'product_batch_id' => (int) $assignment->product_batch_id,
                    'quantity' => (string) $assignment->quantity,
                    'unit_cost' => (string) $assignment->unit_cost,
                    'total_cost' => (string) $assignment->total_cost,
                ])
                ->all();
            $serialIds = $sourceMovement->serialAssignments()
                ->pluck('product_serial_id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $this->inventory->receive(
                warehouseId: $source->id,
                productId: (int) $item->product_id,
                quantity: (string) $item->quantity,
                unitCost: (string) $sourceMovement->unit_cost,
                movementDate: $sourceMovement->movement_date->toDateString(),
                idempotencyKey: "inventory-transfer:{$transfer->id}:reversal:item:{$item->id}",
                movementType: InventoryMovementType::Transfer,
                source: $transfer,
                createdBy: $actor->id,
                reference: $transfer->transfer_number,
                description: 'برگشت موجودی مبدأ در ابطال انتقال بین شعب',
                exactTotalCost: (string) $item->total_cost,
                serialIds: $serialIds,
                batchAllocations: $batchAllocations,
                costSourceMovement: $sourceMovement,
            );
        }

        $dispatchEntry = $transfer->source_journal_entry_id === null
            ? null
            : JournalEntry::query()->find($transfer->source_journal_entry_id);

        if ($dispatchEntry === null) {
            throw new DomainException('سند ارسال انتقال برای ابطال پیدا نشد.');
        }

        $reversalEntry = $dispatchEntry->reversal()->exists()
            ? $dispatchEntry->reversal()->firstOrFail()
            : $this->posting->postReversal($dispatchEntry, $actor, [
                'description' => "ابطال انتقال بین شعبه {$transfer->transfer_number}",
            ]);

        $transfer->recordReversal($reversalEntry, $actor);
        $this->audit->record(
            'inventory_transfer_reversed',
            $transfer,
            ['status' => $oldStatus],
            [
                'status' => 'reversed',
                'reason' => $transfer->reversal_reason,
                'reversal_journal_entry_id' => $reversalEntry->id,
            ],
            "ابطال انتقال بین شعبه {$transfer->transfer_number}",
        );
    }

    private function assertReversalChronology(InventoryTransfer $transfer): void
    {
        $receiptIds = $transfer->receipts()->pluck('id')->all();
        $sourceMovements = InventoryMovement::query()
            ->where('source_type', $transfer->getMorphClass())
            ->where('source_id', $transfer->id)
            ->where('direction', InventoryDirection::Out)
            ->where('movement_type', InventoryMovementType::Transfer)
            ->get();

        foreach ($sourceMovements as $movement) {
            $laterExists = InventoryMovement::query()
                ->where('warehouse_id', $movement->warehouse_id)
                ->where('product_id', $movement->product_id)
                ->where('id', '!=', $movement->id)
                ->where(function ($query) use ($movement): void {
                    $query->whereDate('movement_date', '>', $movement->movement_date)
                        ->orWhere(function ($query) use ($movement): void {
                            $query->whereDate('movement_date', $movement->movement_date)
                                ->where('id', '>', $movement->id);
                        });
                })
                ->where(function ($query) use ($transfer): void {
                    $query->whereNull('source_type')
                        ->orWhere('source_type', '!=', $transfer->getMorphClass())
                        ->orWhereNull('source_id')
                        ->orWhere('source_id', '!=', $transfer->id);
                })
                ->exists();

            if ($laterExists) {
                throw new DomainException('ابطال انتقال فقط زمانی مجاز است که برای کالاهای آن در مبدأ گردش بعدی ثبت نشده باشد.');
            }
        }

        $receiptMovements = InventoryMovement::query()
            ->where('source_type', InventoryTransferReceipt::class)
            ->whereIn('source_id', $receiptIds)
            ->where('direction', InventoryDirection::In)
            ->where('movement_type', InventoryMovementType::Transfer)
            ->get();

        foreach ($receiptMovements as $movement) {
            $laterExists = InventoryMovement::query()
                ->where('warehouse_id', $movement->warehouse_id)
                ->where('product_id', $movement->product_id)
                ->where('id', '!=', $movement->id)
                ->where(function ($query) use ($movement): void {
                    $query->whereDate('movement_date', '>', $movement->movement_date)
                        ->orWhere(function ($query) use ($movement): void {
                            $query->whereDate('movement_date', $movement->movement_date)
                                ->where('id', '>', $movement->id);
                        });
                })
                ->where(function ($query) use ($receiptIds): void {
                    $query->whereNull('source_type')
                        ->orWhere('source_type', '!=', InventoryTransferReceipt::class)
                        ->orWhereNull('source_id')
                        ->orWhereNotIn('source_id', $receiptIds);
                })
                ->exists();

            if ($laterExists) {
                throw new DomainException('ابطال انتقال فقط زمانی مجاز است که برای کالاهای دریافت‌شده در مقصد گردش بعدی ثبت نشده باشد.');
            }
        }
    }

    private function postDiscrepancyEntry(
        Store $store,
        Warehouse $source,
        Branch $sourceBranch,
        InventoryTransferDiscrepancy $discrepancy,
        int $fiscalYearId,
        int $periodId,
        string $totalCost,
        string $reason,
        User $actor,
        string $date,
    ): JournalEntry {
        $branchDimension = $this->dimensions->branchValue($store, $sourceBranch);

        return $this->posting->post([
            'store_id' => $store->id,
            'branch_id' => $sourceBranch->id,
            'fiscal_year_id' => $fiscalYearId,
            'accounting_period_id' => $periodId,
            'entry_date' => $date,
            'description' => "مغایرت انتقال بین شعب {$discrepancy->transfer->transfer_number}",
            'source_type' => $discrepancy->getMorphClass(),
            'source_id' => $discrepancy->id,
            'warehouse_id' => $source->id,
            'created_by' => $actor->id,
        ], [
            [
                'account_id' => $this->settings->defaultAccountId('inventory_adjustment_loss', $store->id),
                'debit' => $totalCost,
                'credit' => '0.00',
                'description' => 'زیان مغایرت انتقال بین شعب: '.$reason,
            ],
            [
                'account_id' => $this->settings->defaultAccountId('goods_in_transit', $store->id),
                'debit' => '0.00',
                'credit' => $totalCost,
                'description' => 'کاهش کالای در راه به دلیل مغایرت',
                'dimensions' => [[
                    'dimension_type_id' => $branchDimension->dimension_type_id,
                    'dimension_value_id' => $branchDimension->id,
                ]],
            ],
        ], $actor);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, mixed>
     */
    public function paginate(
        Store $store,
        array $filters,
        ?int $branchId,
        bool $includeCosts,
    ): LengthAwarePaginator {
        $status = $filters['status'] ?? null;

        return InventoryTransfer::query()
            ->where('store_id', $store->id)
            ->when($branchId !== null, fn ($query) => $query
                ->where(fn ($query) => $query
                    ->where('branch_id', $branchId)
                    ->orWhere('destination_branch_id', $branchId)))
            ->with([
                'sourceBranch:id,code,name',
                'sourceWarehouse:id,code,name',
                'destinationWarehouse:id,code,name',
                'destinationBranch:id,code,name',
                'product:id,code,name,unit',
                'items.product:id,code,name,unit',
                'creator:id,name',
            ])
            ->when($filters['warehouse_id'] ?? null, fn ($query, $warehouseId) => $query
                ->where(fn ($query) => $query
                    ->where('source_warehouse_id', $warehouseId)
                    ->orWhere('destination_warehouse_id', $warehouseId)))
            ->when($status === 'open_transit', fn ($query) => $query
                ->whereIn('status', ['in_transit', 'partially_received']))
            ->when($status !== null && $status !== 'open_transit', fn ($query) => $query
                ->where('status', $status))
            ->orderByDesc('transfer_date')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (InventoryTransfer $transfer): array => $this->row($transfer, $branchId, $includeCosts));
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(InventoryTransfer $transfer, int $activeBranchId, bool $includeCosts): array
    {
        return [
            ...$this->detailModel($transfer)->toArray(),
            ...$this->row($transfer->loadMissing([
                'items.product',
                'items.sourceMovement',
                'receipts.items',
                'discrepancies',
            ]), $activeBranchId, $includeCosts),
            'receipts' => $transfer->receipts->map(fn (InventoryTransferReceipt $receipt): array => [
                'id' => $receipt->id,
                'receipt_date' => CarbonImmutable::parse($receipt->receipt_date)->toDateString(),
                'quantity' => (string) $receipt->quantity,
                'total_cost' => $includeCosts ? (string) $receipt->total_cost : null,
                'notes' => $receipt->notes,
                'journal_entry_id' => $receipt->journal_entry_id,
            ])->values()->all(),
            'discrepancies' => $transfer->discrepancies->map(fn (InventoryTransferDiscrepancy $row): array => [
                'quantity' => (string) $row->quantity,
                'total_cost' => $includeCosts ? (string) $row->total_cost : null,
                'reason' => $row->reason,
                'approved_at' => $row->approved_at === null
                    ? null
                    : CarbonImmutable::parse($row->approved_at)->toDateTimeString(),
            ])->values()->all(),
        ];
    }

    private function detailModel(InventoryTransfer $transfer): InventoryTransfer
    {
        return $transfer->load([
            'sourceBranch',
            'sourceWarehouse',
            'destinationWarehouse',
            'destinationBranch',
            'product',
            'items.product',
            'items.sourceMovement',
            'creator',
            'dispatcher',
            'receiver',
            'sourceJournalEntry',
            'reversalRequester',
            'reversalSourceApprover',
            'reversalDestinationApprover',
            'reversalJournalEntry',
            'receipts.items',
            'discrepancies',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(InventoryTransfer $transfer, ?int $activeBranchId, bool $includeCosts): array
    {
        $items = $transfer->items->map(function (InventoryTransferItem $item) use ($includeCosts): array {
            $row = [
                'id' => $item->id,
                'product' => $item->product->only(['id', 'code', 'name', 'unit']),
                'quantity' => Decimal::normalize($item->quantity, 3),
                'received_quantity' => Decimal::normalize($item->received_quantity, 3),
                'remaining_quantity' => $item->remainingQuantity(),
                'discrepancy_quantity' => Decimal::normalize($item->discrepancy_quantity, 3),
                'is_tracked' => (bool) ($item->product->track_batches || $item->product->track_serials),
            ];

            if ($includeCosts) {
                $row['unit_cost'] = $item->unit_cost === null ? null : Decimal::normalize($item->unit_cost, 4);
                $row['total_cost'] = $item->total_cost === null ? null : Decimal::normalize($item->total_cost, 2);
                $row['received_total_cost'] = Decimal::normalize($item->received_total_cost, 2);
                $row['remaining_total_cost'] = $item->remainingCost();
            }

            return $row;
        })->values()->all();

        $row = [
            'id' => $transfer->id,
            'transfer_number' => $transfer->transfer_number,
            'status' => $transfer->status,
            'status_label' => $this->statusLabel($transfer->status),
            'transfer_date' => $transfer->transfer_date->toDateString(),
            'dispatched_at' => $transfer->dispatched_at === null
                ? null
                : CarbonImmutable::parse($transfer->dispatched_at)->toDateTimeString(),
            'received_at' => $transfer->received_at === null
                ? null
                : CarbonImmutable::parse($transfer->received_at)->toDateTimeString(),
            'quantity' => $transfer->quantity === null ? null : Decimal::normalize($transfer->quantity, 3),
            'item_count' => count($items),
            'reference' => $transfer->reference,
            'notes' => $transfer->notes,
            'source_branch' => $transfer->sourceBranch?->only(['id', 'code', 'name']),
            'source_warehouse' => $transfer->sourceWarehouse->only(['id', 'code', 'name']),
            'destination_warehouse' => $transfer->destinationWarehouse->only(['id', 'code', 'name']),
            'destination_branch' => $transfer->destinationBranch?->only(['id', 'code', 'name']),
            'product' => $transfer->product->only(['id', 'code', 'name', 'unit']),
            'items' => $items,
            'creator' => $transfer->creator?->name,
            'dispatcher' => $transfer->dispatcher?->name,
            'receiver' => $transfer->receiver?->name,
            'source_journal_entry_id' => $transfer->source_journal_entry_id,
            'active_branch_side' => (int) $transfer->branch_id === $activeBranchId
                ? 'source'
                : ((int) $transfer->destination_branch_id === $activeBranchId ? 'destination' : null),
            'reversal_requested_at' => $transfer->reversal_requested_at === null
                ? null
                : CarbonImmutable::parse($transfer->reversal_requested_at)->toDateTimeString(),
            'reversal_requested_by' => $transfer->reversalRequester?->name,
            'reversal_reason' => $transfer->reversal_reason,
            'reversal_source_approved_at' => $transfer->reversal_source_approved_at === null
                ? null
                : CarbonImmutable::parse($transfer->reversal_source_approved_at)->toDateTimeString(),
            'reversal_source_approved_by' => $transfer->reversalSourceApprover?->name,
            'reversal_destination_approved_at' => $transfer->reversal_destination_approved_at === null
                ? null
                : CarbonImmutable::parse($transfer->reversal_destination_approved_at)->toDateTimeString(),
            'reversal_destination_approved_by' => $transfer->reversalDestinationApprover?->name,
            'reversed_at' => $transfer->reversed_at === null
                ? null
                : CarbonImmutable::parse($transfer->reversed_at)->toDateTimeString(),
            'reversal_journal_entry_id' => $transfer->reversal_journal_entry_id,
            'can_receive' => (int) $transfer->destination_branch_id === $activeBranchId
                && in_array($transfer->status, ['in_transit', 'partially_received'], true),
            'can_record_discrepancy' => (int) $transfer->destination_branch_id === $activeBranchId
                && in_array($transfer->status, ['in_transit', 'partially_received'], true),
            'is_source_branch' => (int) $transfer->branch_id === $activeBranchId,
            'is_destination_branch' => (int) $transfer->destination_branch_id === $activeBranchId,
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
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'in_transit' => 'در راه',
            'partially_received' => 'دریافت جزئی',
            'received' => 'دریافت‌شده',
            'discrepancy' => 'دارای مغایرت',
            'reversed' => 'ابطال‌شده',
            default => 'ثبت‌شده',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSnapshot(InventoryTransfer $transfer): array
    {
        return [
            'status' => $transfer->status,
            'source_branch_id' => (int) $transfer->branch_id,
            'destination_branch_id' => (int) $transfer->destination_branch_id,
            'source_warehouse_id' => (int) $transfer->source_warehouse_id,
            'destination_warehouse_id' => (int) $transfer->destination_warehouse_id,
            'quantity' => $transfer->quantity === null ? null : (string) $transfer->quantity,
            'total_cost' => $transfer->total_cost === null ? null : (string) $transfer->total_cost,
            'transfer_date' => $transfer->transfer_date->toDateString(),
        ];
    }

    /**
     * @param  array<int, array{transfer_item_id: int|string, quantity: string|int|float}>  $items
     * @return array<int, array{transfer_item_id: int, quantity: string}>
     */
    private function normalizedReceiptItems(array $items): array
    {
        if ($items === []) {
            throw new DomainException('دریافت باید حداقل یک ردیف داشته باشد.');
        }

        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            $itemId = (int) $item['transfer_item_id'];
            $quantity = Decimal::normalize($item['quantity'], 3);

            if ($itemId <= 0 || isset($seen[$itemId])) {
                throw new DomainException('ردیف‌های دریافت معتبر نیستند.');
            }

            $seen[$itemId] = true;

            if (Decimal::isZero($quantity)) {
                continue;
            }

            if (! Decimal::isPositive($quantity)) {
                throw new DomainException('مقدار دریافت نمی‌تواند منفی باشد.');
            }

            $normalized[] = [
                'transfer_item_id' => $itemId,
                'quantity' => $quantity,
            ];
        }

        if ($normalized === []) {
            throw new DomainException('دریافت باید حداقل یک ردیف با مقدار مثبت داشته باشد.');
        }

        usort($normalized, fn (array $left, array $right): int => $left['transfer_item_id'] <=> $right['transfer_item_id']);

        return $normalized;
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
                    'quantity' => Decimal::normalize($item->quantity, 3),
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
            $quantity = Decimal::normalize($item['quantity'], 3);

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
}
