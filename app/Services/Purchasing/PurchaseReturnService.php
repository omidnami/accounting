<?php

namespace App\Services\Purchasing;

use App\Enums\DocumentType;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\ProductSerialStatus;
use App\Models\AccountingPeriod;
use App\Models\DimensionValue;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\SettingService;
use App\Services\Inventory\InventoryService;
use App\Services\Parties\PartySnapshotService;
use App\Services\Returns\ReturnableQuantityService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PurchaseReturnService
{
    public function __construct(
        private readonly DocumentNumberService $documentNumbers,
        private readonly InventoryService $inventory,
        private readonly PostingService $posting,
        private readonly SettingService $settings,
        private readonly ReturnableQuantityService $returnableQuantities,
        private readonly AccountingPeriodLockService $periods,
        private readonly PartySnapshotService $partySnapshots,
    ) {}

    /**
     * @param  array<int, array{invoice_item_id: int, quantity: string|int|float}>  $items
     */
    public function createDraft(
        Invoice $purchaseInvoice,
        array $items,
        string $returnDate,
        ?int $createdBy = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): Invoice {
        if ($items === []) {
            throw new DomainException('برگشت خرید باید حداقل یک قلم داشته باشد.');
        }

        $requestPayload = $this->draftRequestPayload(
            $purchaseInvoice,
            $items,
            $returnDate,
            $createdBy,
            $notes,
        );
        $requestHash = IdempotencyHasher::hash('purchase.return.draft', $requestPayload);

        try {
            return DB::transaction(function () use (
                $purchaseInvoice,
                $items,
                $returnDate,
                $createdBy,
                $notes,
                $idempotencyKey,
                $requestHash,
            ): Invoice {
                if ($idempotencyKey !== null) {
                    $existing = Invoice::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing) {
                        return $this->resolveIdempotentReturn($existing, $requestHash);
                    }
                }

                $original = Invoice::query()
                    ->with(['items', 'supplier.party'])
                    ->lockForUpdate()
                    ->findOrFail($purchaseInvoice->id);

                if ($original->type !== InvoiceType::Purchase
                    || ! in_array($original->status, [
                        InvoiceStatus::Confirmed,
                        InvoiceStatus::PartiallyPaid,
                        InvoiceStatus::Paid,
                    ], true)) {
                    throw new DomainException('فاکتور خرید باید تأییدشده باشد تا برگشت ثبت شود.');
                }

                if (! $original->supplier?->party) {
                    throw new DomainException('طرف‌حساب فاکتور خرید معتبر نیست.');
                }

                if ((int) $original->supplier->party->store_id !== (int) $original->store_id) {
                    throw new DomainException('طرف‌حساب باید متعلق به فروشگاه فاکتور باشد.');
                }

                $returnDateValue = CarbonImmutable::parse($returnDate);
                $periodContext = $this->periods->lockOpenPeriod(
                    $original->store_id,
                    $original->branch_id,
                    $original->fiscal_year_id,
                    $returnDate,
                );
                $fiscalYear = $periodContext['fiscal_year'];

                if ($returnDateValue->lessThan($fiscalYear->starts_on)
                    || $returnDateValue->greaterThan($fiscalYear->ends_on)) {
                    throw new DomainException('تاریخ برگشت خرید باید داخل سال مالی فاکتور اصلی باشد.');
                }

                if ($returnDateValue->lessThan($original->invoice_date)) {
                    throw new DomainException('تاریخ برگشت خرید نمی‌تواند قبل از تاریخ فاکتور اصلی باشد.');
                }

                $returnInvoice = Invoice::query()->create([
                    'store_id' => $original->store_id,
                    'branch_id' => $original->branch_id,
                    'fiscal_year_id' => $original->fiscal_year_id,
                    'invoice_number' => $this->documentNumbers->next(
                        $original->store_id,
                        $original->branch_id,
                        $original->fiscal_year_id,
                        DocumentType::PurchaseReturn,
                    ),
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_request_hash' => $requestHash,
                    'type' => InvoiceType::PurchaseReturn,
                    'invoice_date' => $returnDate,
                    'customer_id' => null,
                    'supplier_id' => $original->supplier_id,
                    'parent_invoice_id' => $original->id,
                    'party_snapshot' => $this->partySnapshots->capture($original->supplier->party),
                    'cost_center_dimension_value_id' => $original->cost_center_dimension_value_id,
                    'profit_center_dimension_value_id' => $original->profit_center_dimension_value_id,
                    'cost_center_code_snapshot' => $original->cost_center_code_snapshot,
                    'cost_center_name_snapshot' => $original->cost_center_name_snapshot,
                    'profit_center_code_snapshot' => $original->profit_center_code_snapshot,
                    'profit_center_name_snapshot' => $original->profit_center_name_snapshot,
                    'subtotal' => '0.00',
                    'discount_total' => '0.00',
                    'tax_total' => '0.00',
                    'total' => '0.00',
                    'notes' => $notes,
                    'created_by' => $createdBy,
                ]);

                $subtotal = '0.00';
                $discountTotal = '0.00';
                $taxTotal = '0.00';
                $total = '0.00';

                foreach (array_values($items) as $index => $requested) {
                    $originalItem = $original->items->firstWhere('id', (int) $requested['invoice_item_id']);

                    if (! $originalItem) {
                        throw new DomainException('ردیف انتخاب‌شده متعلق به فاکتور خرید نیست.');
                    }

                    $quantity = Decimal::normalize($requested['quantity'], Decimal::QUANTITY_SCALE);

                    if (! Decimal::isPositive($quantity)) {
                        throw new DomainException('مقدار برگشت باید بزرگ‌تر از صفر باشد.');
                    }

                    $state = $this->returnableQuantities->stateFor(
                        $originalItem,
                        InvoiceType::PurchaseReturn,
                        true,
                    );
                    $remaining = $state['remaining_quantity'];

                    if (Decimal::compare($quantity, $remaining, Decimal::QUANTITY_SCALE) > 0) {
                        throw new DomainException('مقدار برگشت از مقدار قابل برگشت ردیف بیشتر است.');
                    }

                    $isFinal = Decimal::compare($quantity, $remaining, Decimal::QUANTITY_SCALE) === 0;
                    $gross = Decimal::multiply($quantity, $originalItem->unit_price, Decimal::MONEY_SCALE);
                    $discount = $this->returnableQuantities->allocateMoney(
                        $originalItem->discount_amount,
                        $state['returned_discount'],
                        $quantity,
                        $state['returned_quantity'],
                        $originalItem->quantity,
                        $isFinal,
                    );
                    $taxable = Decimal::subtract($gross, $discount, Decimal::MONEY_SCALE);
                    $taxAmount = $this->returnableQuantities->allocateMoney(
                        $originalItem->tax_amount,
                        $state['returned_tax'],
                        $quantity,
                        $state['returned_quantity'],
                        $originalItem->quantity,
                        $isFinal,
                    );
                    $lineTotal = Decimal::add($taxable, $taxAmount, Decimal::MONEY_SCALE);

                    $returnInvoice->items()->create([
                        'parent_invoice_item_id' => $originalItem->id,
                        'product_id' => $originalItem->product_id,
                        'product_code' => $originalItem->product_code,
                        'product_name' => $originalItem->product_name,
                        'unit' => $originalItem->unit,
                        'unit_of_measure_id' => $originalItem->unit_of_measure_id,
                        'unit_name_snapshot' => $originalItem->unit_name_snapshot ?? $originalItem->unit,
                        'conversion_factor_snapshot' => $originalItem->conversion_factor_snapshot ?? '1.000000',
                        'quantity' => $quantity,
                        'base_quantity' => Decimal::multiply(
                            $quantity,
                            $originalItem->conversion_factor_snapshot ?? '1',
                            Decimal::QUANTITY_SCALE,
                        ),
                        'unit_price' => $originalItem->unit_price,
                        'discount_amount' => $discount,
                        'tax_rate' => $originalItem->tax_rate,
                        'tax_amount' => $taxAmount,
                        'line_total' => $lineTotal,
                        'sort_order' => $index + 1,
                    ]);

                    $subtotal = Decimal::add($subtotal, $gross, Decimal::MONEY_SCALE);
                    $discountTotal = Decimal::add($discountTotal, $discount, Decimal::MONEY_SCALE);
                    $taxTotal = Decimal::add($taxTotal, $taxAmount, Decimal::MONEY_SCALE);
                    $total = Decimal::add($total, $lineTotal, Decimal::MONEY_SCALE);
                }

                $returnInvoice->forceFill([
                    'subtotal' => $subtotal,
                    'discount_total' => $discountTotal,
                    'tax_total' => $taxTotal,
                    'total' => $total,
                ])->save();

                return $returnInvoice->refresh()->load('items');
            }, attempts: 3);
        } catch (QueryException $exception) {
            if ($idempotencyKey === null || (string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            $existing = Invoice::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (! $existing) {
                throw $exception;
            }

            $this->resolveIdempotentReturn($existing, $requestHash);

            return $existing->load('items');
        }
    }

    /**
     * @param  array<int, array{invoice_item_id: int, quantity: string|int|float}>  $items
     */
    public function updateDraft(
        Invoice $returnInvoice,
        array $items,
        string $returnDate,
        ?string $notes = null,
    ): Invoice {
        if ($items === []) {
            throw new DomainException('برگشت خرید باید حداقل یک قلم داشته باشد.');
        }

        return DB::transaction(function () use (
            $returnInvoice,
            $items,
            $returnDate,
            $notes,
        ): Invoice {
            $returnSnapshot = Invoice::query()->findOrFail($returnInvoice->id);
            $original = Invoice::query()
                ->with(['items', 'supplier.party'])
                ->lockForUpdate()
                ->findOrFail($returnSnapshot->parent_invoice_id);
            $return = Invoice::query()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($returnInvoice->id);

            if ($return->type !== InvoiceType::PurchaseReturn
                || $original->type !== InvoiceType::Purchase
                || (int) $return->parent_invoice_id !== (int) $original->id
                || (int) $return->store_id !== (int) $original->store_id
                || (int) $return->branch_id !== (int) $original->branch_id
                || $return->status !== InvoiceStatus::Draft) {
                throw new DomainException('فقط پیش‌نویس برگشت خرید قابل ویرایش است.');
            }

            if (! in_array($original->status, [
                InvoiceStatus::Confirmed,
                InvoiceStatus::PartiallyPaid,
                InvoiceStatus::Paid,
            ], true)
                || ! $original->supplier?->party
                || (int) $original->supplier->party->store_id !== (int) $original->store_id) {
                throw new DomainException('فاکتور خرید معتبر و متعلق به فروشگاه برای برگشت یافت نشد.');
            }

            $returnDateValue = CarbonImmutable::parse($returnDate);
            $this->periods->lockOpenPeriod(
                $original->store_id,
                $original->branch_id,
                $original->fiscal_year_id,
                $returnDate,
            );

            if ($returnDateValue->lessThan($original->invoice_date)
                || $returnDateValue->lessThan($original->fiscalYear->starts_on)
                || $returnDateValue->greaterThan($original->fiscalYear->ends_on)) {
                throw new DomainException('تاریخ برگشت خرید باید داخل سال مالی و بعد از فاکتور اصلی باشد.');
            }

            $return->items()->delete();
            $subtotal = '0.00';
            $discountTotal = '0.00';
            $taxTotal = '0.00';
            $total = '0.00';

            foreach (array_values($items) as $index => $requested) {
                $originalItem = $original->items
                    ->firstWhere('id', (int) $requested['invoice_item_id']);

                if (! $originalItem) {
                    throw new DomainException('ردیف انتخاب‌شده متعلق به فاکتور خرید نیست.');
                }

                $quantity = Decimal::normalize($requested['quantity'], Decimal::QUANTITY_SCALE);

                if (! Decimal::isPositive($quantity)) {
                    throw new DomainException('مقدار برگشت باید بزرگ‌تر از صفر باشد.');
                }

                $state = $this->returnableQuantities->stateFor(
                    $originalItem,
                    InvoiceType::PurchaseReturn,
                    true,
                );
                $remaining = $state['remaining_quantity'];

                if (Decimal::compare($quantity, $remaining, Decimal::QUANTITY_SCALE) > 0) {
                    throw new DomainException('مقدار برگشت از مقدار قابل برگشت ردیف بیشتر است.');
                }

                $isFinal = Decimal::compare($quantity, $remaining, Decimal::QUANTITY_SCALE) === 0;
                $gross = Decimal::multiply($quantity, $originalItem->unit_price, Decimal::MONEY_SCALE);
                $discount = $this->returnableQuantities->allocateMoney(
                    $originalItem->discount_amount,
                    $state['returned_discount'],
                    $quantity,
                    $state['returned_quantity'],
                    $originalItem->quantity,
                    $isFinal,
                );
                $taxAmount = $this->returnableQuantities->allocateMoney(
                    $originalItem->tax_amount,
                    $state['returned_tax'],
                    $quantity,
                    $state['returned_quantity'],
                    $originalItem->quantity,
                    $isFinal,
                );
                $lineTotal = Decimal::add(
                    Decimal::subtract($gross, $discount, Decimal::MONEY_SCALE),
                    $taxAmount,
                    Decimal::MONEY_SCALE,
                );

                $return->items()->create([
                    'parent_invoice_item_id' => $originalItem->id,
                    'product_id' => $originalItem->product_id,
                    'product_code' => $originalItem->product_code,
                    'product_name' => $originalItem->product_name,
                    'unit' => $originalItem->unit,
                    'unit_of_measure_id' => $originalItem->unit_of_measure_id,
                    'unit_name_snapshot' => $originalItem->unit_name_snapshot ?? $originalItem->unit,
                    'conversion_factor_snapshot' => $originalItem->conversion_factor_snapshot ?? '1.000000',
                    'quantity' => $quantity,
                    'base_quantity' => Decimal::multiply(
                        $quantity,
                        $originalItem->conversion_factor_snapshot ?? '1',
                        Decimal::QUANTITY_SCALE,
                    ),
                    'unit_price' => $originalItem->unit_price,
                    'discount_amount' => $discount,
                    'tax_rate' => $originalItem->tax_rate,
                    'tax_amount' => $taxAmount,
                    'line_total' => $lineTotal,
                    'sort_order' => $index + 1,
                ]);

                $subtotal = Decimal::add($subtotal, $gross, Decimal::MONEY_SCALE);
                $discountTotal = Decimal::add($discountTotal, $discount, Decimal::MONEY_SCALE);
                $taxTotal = Decimal::add($taxTotal, $taxAmount, Decimal::MONEY_SCALE);
                $total = Decimal::add($total, $lineTotal, Decimal::MONEY_SCALE);
            }

            $requestHash = IdempotencyHasher::hash('purchase.return.draft', $this->draftRequestPayload(
                $original,
                $items,
                $returnDate,
                $return->created_by === null ? null : (int) $return->created_by,
                $notes,
            ));

            $return->forceFill([
                'invoice_date' => $returnDate,
                'notes' => $notes,
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'total' => $total,
                'idempotency_request_hash' => $requestHash,
            ])->save();

            return $return->refresh()->load('items');
        }, attempts: 3);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function returnableItems(Invoice $purchaseInvoice): array
    {
        if ($purchaseInvoice->type !== InvoiceType::Purchase
            || ! in_array($purchaseInvoice->status, [
                InvoiceStatus::Confirmed,
                InvoiceStatus::PartiallyPaid,
                InvoiceStatus::Paid,
            ], true)) {
            return [];
        }

        $purchaseInvoice->loadMissing('items');

        return $purchaseInvoice->items
            ->map(fn (InvoiceItem $item): array => [
                'id' => $item->id,
                'product_code' => $item->product_code,
                'product_name' => $item->product_name,
                'unit' => $item->unit,
                'quantity' => $item->quantity,
                'returnable_quantity' => $this->returnableQuantities->remainingFor(
                    $item,
                    InvoiceType::PurchaseReturn,
                ),
                'unit_price' => $item->unit_price,
                'discount_amount' => $item->discount_amount,
                'tax_rate' => $item->tax_rate,
                'tax_amount' => $item->tax_amount,
                'line_total' => $item->line_total,
            ])
            ->filter(fn (array $item): bool => Decimal::isPositive($item['returnable_quantity']))
            ->values()
            ->all();
    }

    public function confirm(Invoice $returnInvoice, int $warehouseId, User $approver): Invoice
    {
        return DB::transaction(function () use ($returnInvoice, $warehouseId, $approver): Invoice {
            $returnSnapshot = Invoice::query()->findOrFail($returnInvoice->id);
            $original = Invoice::query()
                ->with('items')
                ->lockForUpdate()
                ->findOrFail($returnSnapshot->parent_invoice_id);
            $return = Invoice::query()
                ->with(['items', 'parentInvoice', 'supplier.party'])
                ->lockForUpdate()
                ->findOrFail($returnInvoice->id);

            if ($return->type !== InvoiceType::PurchaseReturn
                || $original->type !== InvoiceType::Purchase
                || (int) $return->parent_invoice_id !== (int) $original->id) {
                throw new DomainException('فاکتور اصلی برگشت خرید معتبر نیست.');
            }

            $warehouse = Warehouse::query()->findOrFail($warehouseId);

            if ((int) $warehouse->store_id !== (int) $return->store_id
                || (int) $warehouse->branch_id !== (int) $return->branch_id) {
                throw new DomainException('انبار باید متعلق به فروشگاه و شعبه سند برگشت باشد.');
            }

            if ($return->status === InvoiceStatus::Confirmed) {
                $this->assertConfirmedWarehouse(
                    $return,
                    $warehouseId,
                    InventoryMovementType::PurchaseReturn,
                );

                return $return->load(['items', 'parentInvoice']);
            }

            if ($return->status !== InvoiceStatus::Draft) {
                throw new DomainException('فقط برگشت خرید پیش‌نویس قابل تأیید است.');
            }

            $supplier = $return->supplier;

            if (! $supplier?->party) {
                throw new DomainException('طرف‌حساب برگشت خرید معتبر نیست.');
            }

            if ((int) $supplier->party->store_id !== (int) $return->store_id) {
                throw new DomainException('طرف‌حساب باید متعلق به فروشگاه برگشت باشد.');
            }

            $return->forceFill([
                'party_snapshot' => $this->partySnapshots->capture($supplier->party),
            ])->save();

            $period = AccountingPeriod::query()
                ->where('store_id', $return->store_id)
                ->where('fiscal_year_id', $return->fiscal_year_id)
                ->where('starts_on', '<=', $return->invoice_date)
                ->where('ends_on', '>=', $return->invoice_date)
                ->first();

            if (! $period) {
                throw new DomainException('برای تاریخ برگشت، دوره مالی پیدا نشد.');
            }

            $inventoryCost = '0.00';
            $serviceCost = '0.00';
            $taxTotal = '0.00';
            $subtotal = '0.00';
            $discountTotal = '0.00';
            $total = '0.00';

            foreach ($return->items->sortBy([['product_id', 'asc'], ['id', 'asc']])->values() as $item) {
                $originalItem = $original->items
                    ->firstWhere('id', $item->parent_invoice_item_id);

                if (! $originalItem) {
                    throw new DomainException('ردیف اصلی برگشت خرید پیدا نشد.');
                }

                $state = $this->returnableQuantities->stateFor(
                    $originalItem,
                    InvoiceType::PurchaseReturn,
                    true,
                );
                $remaining = $state['remaining_quantity'];

                if (Decimal::compare($item->quantity, $remaining, Decimal::QUANTITY_SCALE) > 0) {
                    throw new DomainException('مقدار تأییدشده برگشت خرید از مقدار قابل برگشت ردیف بیشتر است.');
                }

                $isFinal = Decimal::compare(
                    $item->quantity,
                    $remaining,
                    Decimal::QUANTITY_SCALE,
                ) === 0;
                $gross = Decimal::multiply(
                    $item->quantity,
                    $originalItem->unit_price,
                    Decimal::MONEY_SCALE,
                );
                $discount = $this->returnableQuantities->allocateMoney(
                    $originalItem->discount_amount,
                    $state['returned_discount'],
                    $item->quantity,
                    $state['returned_quantity'],
                    $originalItem->quantity,
                    $isFinal,
                );
                $taxAmount = $this->returnableQuantities->allocateMoney(
                    $originalItem->tax_amount,
                    $state['returned_tax'],
                    $item->quantity,
                    $state['returned_quantity'],
                    $originalItem->quantity,
                    $isFinal,
                );
                $lineTotal = Decimal::add(
                    Decimal::subtract($gross, $discount, Decimal::MONEY_SCALE),
                    $taxAmount,
                    Decimal::MONEY_SCALE,
                );
                $baseQuantity = Decimal::normalize(
                    $item->base_quantity ?? Decimal::multiply(
                        $item->quantity,
                        $originalItem->conversion_factor_snapshot ?? '1',
                        Decimal::QUANTITY_SCALE,
                    ),
                    Decimal::QUANTITY_SCALE,
                );
                $item->forceFill([
                    'base_quantity' => $baseQuantity,
                    'discount_amount' => $discount,
                    'tax_amount' => $taxAmount,
                    'line_total' => $lineTotal,
                ])->save();

                $product = Product::query()->findOrFail($item->product_id);

                if ($product->isStockItem()) {
                    $trace = $this->traceForPurchaseReturn(
                        $original,
                        $product,
                        $baseQuantity,
                        $originalItem,
                        $warehouseId,
                    );
                    $movement = $this->inventory->issue(
                        warehouseId: $warehouseId,
                        productId: $item->product_id,
                        quantity: $baseQuantity,
                        movementDate: $return->invoice_date->toDateString(),
                        idempotencyKey: "purchase-return:{$return->id}:item:{$item->id}:warehouse:{$warehouseId}",
                        movementType: InventoryMovementType::PurchaseReturn,
                        source: $return,
                        sourceItem: $item,
                        createdBy: $approver->id,
                        reference: $return->invoice_number,
                        description: 'خروج انبار برای برگشت خرید',
                        serialIds: $trace['serial_ids'],
                        batchAllocations: $trace['batch_allocations'],
                        costSourceMovement: $trace['movement'],
                    );

                    $inventoryCost = Decimal::add($inventoryCost, $movement->total_cost, Decimal::MONEY_SCALE);
                } else {
                    $itemCost = $this->returnableQuantities->allocateMoney(
                        $originalItem->total_cost_snapshot ?? '0.00',
                        $state['returned_cost'],
                        $item->quantity,
                        $state['returned_quantity'],
                        $originalItem->quantity,
                        $isFinal,
                    );
                    $serviceCost = Decimal::add($serviceCost, $itemCost, Decimal::MONEY_SCALE);
                    $item->forceFill([
                        'unit_cost_snapshot' => Decimal::divide($itemCost, $baseQuantity, 4),
                        'total_cost_snapshot' => $itemCost,
                    ])->save();
                }
                $taxTotal = Decimal::add($taxTotal, $taxAmount, Decimal::MONEY_SCALE);
                $subtotal = Decimal::add($subtotal, $gross, Decimal::MONEY_SCALE);
                $discountTotal = Decimal::add($discountTotal, $discount, Decimal::MONEY_SCALE);
                $total = Decimal::add($total, $lineTotal, Decimal::MONEY_SCALE);
            }

            $return->forceFill([
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'tax_total' => $taxTotal,
                'total' => $total,
            ])->save();
            $difference = Decimal::subtract(
                Decimal::subtract(
                    Decimal::subtract($total, $inventoryCost, Decimal::MONEY_SCALE),
                    $serviceCost,
                    Decimal::MONEY_SCALE,
                ),
                $taxTotal,
                Decimal::MONEY_SCALE,
            );
            $costCenterDimensions = $this->invoiceCenterPayload($return, 'cost_center');
            $profitCenterDimensions = $this->invoiceCenterPayload($return, 'profit_center');
            $lines = [
                [
                    'account_id' => $this->settings->defaultAccountId('accounts_payable', $return->store_id),
                    'party_id' => $supplier->party_id,
                    'debit' => $total,
                    'credit' => '0.00',
                    'description' => 'کاهش بدهی تأمین‌کننده',
                ],
            ];

            if (Decimal::isPositive($inventoryCost)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('inventory', $return->store_id),
                    'debit' => '0.00',
                    'credit' => $inventoryCost,
                    'description' => 'کاهش موجودی انبار',
                    'dimensions' => $costCenterDimensions,
                ];
            }

            if (Decimal::isPositive($serviceCost)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('services_expense', $return->store_id),
                    'debit' => '0.00',
                    'credit' => $serviceCost,
                    'description' => 'برگشت هزینه خدمات و کالای غیرانباری',
                    'dimensions' => [...$costCenterDimensions, ...$profitCenterDimensions],
                ];
            }

            if (Decimal::isPositive($taxTotal)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('vat_receivable', $return->store_id),
                    'debit' => '0.00',
                    'credit' => $taxTotal,
                    'description' => 'برگشت مالیات خرید',
                ];
            }

            if (! Decimal::isZero($difference)) {
                $differenceAccount = $this->settings->defaultAccountId(
                    'purchase_return_difference',
                    $return->store_id,
                );

                $lines[] = Decimal::isPositive($difference)
                    ? [
                        'account_id' => $differenceAccount,
                        'debit' => '0.00',
                        'credit' => $difference,
                        'description' => 'اختلاف قیمت برگشت خرید',
                        'dimensions' => $costCenterDimensions,
                    ]
                    : [
                        'account_id' => $differenceAccount,
                        'debit' => ltrim($difference, '-'),
                        'credit' => '0.00',
                        'description' => 'اختلاف قیمت برگشت خرید',
                        'dimensions' => $costCenterDimensions,
                    ];
            }

            $return->captureCurrencySnapshot();

            $this->posting->post(
                [
                    'store_id' => $return->store_id,
                    'branch_id' => $return->branch_id,
                    'fiscal_year_id' => $return->fiscal_year_id,
                    'accounting_period_id' => $period->id,
                    'entry_date' => $return->invoice_date->toDateString(),
                    'description' => "ثبت برگشت خرید {$return->invoice_number}",
                    'source_type' => $return->getMorphClass(),
                    'source_id' => $return->id,
                    'warehouse_id' => $warehouseId,
                    'currency_id' => $return->currency_id,
                    'exchange_rate_snapshot' => $return->exchange_rate_snapshot ?? 1,
                    'created_by' => $approver->id,
                ],
                $lines,
                $approver,
            );

            $return->confirmDocument();
            $return->parentInvoice?->syncSettlementStatus();

            return $return->refresh()->load(['items', 'parentInvoice']);
        }, attempts: 3);
    }

    /**
     * @return array{
     *     serial_ids: array<int, int>,
     *     batch_allocations: array<int, array{product_batch_id: int, quantity: string, unit_cost?: string, total_cost?: string}>,
     *     movement: InventoryMovement
     * }
     */
    private function traceForPurchaseReturn(
        Invoice $original,
        Product $product,
        string $returnQuantity,
        ?InvoiceItem $originalItem = null,
        ?int $warehouseId = null,
    ): array {
        $purchaseMovementQuery = InventoryMovement::query()
            ->where('source_type', $original->getMorphClass())
            ->where('source_id', $original->id)
            ->where('product_id', $product->id)
            ->where('direction', 'in')
            ->where('movement_type', InventoryMovementType::Purchase)
            ->with(['batchAssignments.batch', 'serialAssignments.serial'])
            ->lockForUpdate();
        $purchaseMovement = $originalItem === null
            ? null
            : (clone $purchaseMovementQuery)
                ->where('source_item_id', $originalItem->id)
                ->first();
        $purchaseMovement ??= $purchaseMovementQuery->first();

        if (! $purchaseMovement) {
            throw new DomainException('حرکت انبار خرید برای ردیابی برگشت پیدا نشد.');
        }

        $serialIds = [];

        if ($product->track_serials) {
            $serialIds = $purchaseMovement->serialAssignments
                ->map(fn ($assignment): ?ProductSerial => $assignment->serial)
                ->filter(
                    fn (?ProductSerial $serial): bool => $serial?->status === ProductSerialStatus::Available
                        && ($warehouseId === null || (int) $serial->warehouse_id === $warehouseId),
                )
                ->take((int) round((float) $returnQuantity))
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values()
                ->all();

            if (count($serialIds) !== (int) round((float) $returnQuantity)) {
                throw new DomainException(
                    'تعداد سریال قابل برگشت این فاکتور با مقدار درخواستی برابر نیست.',
                );
            }
        }

        if (! $product->track_batches) {
            return ['serial_ids' => $serialIds, 'batch_allocations' => [], 'movement' => $purchaseMovement];
        }

        if ($product->track_serials && $serialIds !== []) {
            $serials = ProductSerial::query()
                ->whereIn('id', $serialIds)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->get();

            if ($serials->count() !== count($serialIds)
                || $serials->contains(
                    fn (ProductSerial $serial): bool => $serial->product_batch_id === null,
                )) {
                throw new DomainException('سریال‌های برگشتی باید سری ساخت معتبر داشته باشند.');
            }

            return [
                'serial_ids' => $serialIds,
                'batch_allocations' => $serials
                    ->groupBy(fn (ProductSerial $serial): int => (int) $serial->product_batch_id)
                    ->map(fn ($group, int|string $batchId): array => [
                        'product_batch_id' => (int) $batchId,
                        'quantity' => number_format($group->count(), 3, '.', ''),
                    ])
                    ->values()
                    ->all(),
                'movement' => $purchaseMovement,
            ];
        }

        $returnedByBatch = [];
        $returnedInvoices = Invoice::query()
            ->where('parent_invoice_id', $original->id)
            ->where('type', InvoiceType::PurchaseReturn)
            ->where('status', InvoiceStatus::Confirmed)
            ->pluck('id');

        if ($returnedInvoices->isNotEmpty()) {
            $previousMovements = InventoryMovement::query()
                ->where('source_type', Invoice::class)
                ->whereIn('source_id', $returnedInvoices)
                ->where('product_id', $product->id)
                ->where('direction', 'out')
                ->with('batchAssignments')
                ->get();

            foreach ($previousMovements as $previousMovement) {
                foreach ($previousMovement->batchAssignments as $assignment) {
                    $returnedByBatch[$assignment->product_batch_id] = Decimal::add(
                        $returnedByBatch[$assignment->product_batch_id] ?? '0.000',
                        $assignment->quantity,
                        3,
                    );
                }
            }
        }

        $remaining = Decimal::normalize($returnQuantity, 3);
        $allocations = [];

        foreach ($purchaseMovement->batchAssignments
            ->sortBy(fn ($assignment): string => $assignment->batch?->expiry_date?->toDateString() ?? '9999-12-31')
            ->values() as $assignment) {
            if (! Decimal::isPositive($remaining)) {
                break;
            }

            $available = Decimal::subtract(
                $assignment->quantity,
                $returnedByBatch[$assignment->product_batch_id] ?? '0.000',
                3,
            );

            if (! Decimal::isPositive($available)) {
                continue;
            }

            $take = Decimal::compare($available, $remaining, 3) >= 0
                ? $remaining
                : $available;
            $allocations[] = [
                'product_batch_id' => (int) $assignment->product_batch_id,
                'quantity' => $take,
            ];
            $remaining = Decimal::subtract($remaining, $take, 3);
        }

        if (Decimal::isPositive($remaining)) {
            throw new DomainException('مقدار سری ساخت قابل برگشت برای این ردیف کافی نیست.');
        }

        return ['serial_ids' => $serialIds, 'batch_allocations' => $allocations, 'movement' => $purchaseMovement];
    }

    /**
     * @param  array<int, array{invoice_item_id: int, quantity: string|int|float}>  $items
     * @return array<string, mixed>
     */
    private function draftRequestPayload(
        Invoice $parentInvoice,
        array $items,
        string $returnDate,
        ?int $createdBy,
        ?string $notes,
    ): array {
        $canonicalItems = collect($items)
            ->map(fn (array $item): array => [
                'invoice_item_id' => (int) $item['invoice_item_id'],
                'quantity' => Decimal::normalize($item['quantity'], Decimal::QUANTITY_SCALE),
            ])
            ->sortBy('invoice_item_id')
            ->values()
            ->all();

        return [
            'store_id' => (int) $parentInvoice->store_id,
            'branch_id' => (int) $parentInvoice->branch_id,
            'fiscal_year_id' => (int) $parentInvoice->fiscal_year_id,
            'parent_invoice_id' => (int) $parentInvoice->id,
            'customer_id' => null,
            'supplier_id' => $parentInvoice->supplier_id === null ? null : (int) $parentInvoice->supplier_id,
            'return_date' => CarbonImmutable::parse($returnDate)->toDateString(),
            'created_by' => $createdBy,
            'notes' => $notes,
            'items' => $canonicalItems,
            'source_invoice_ids' => [(int) $parentInvoice->id],
        ];
    }

    /** @return array<string, mixed> */
    private function persistedDraftPayload(Invoice $return): array
    {
        $items = $return->items()
            ->get()
            ->map(fn (InvoiceItem $item): array => [
                'invoice_item_id' => (int) $item->parent_invoice_item_id,
                'quantity' => Decimal::normalize($item->quantity, Decimal::QUANTITY_SCALE),
            ])
            ->sortBy('invoice_item_id')
            ->values()
            ->all();

        return [
            'store_id' => (int) $return->store_id,
            'branch_id' => (int) $return->branch_id,
            'fiscal_year_id' => (int) $return->fiscal_year_id,
            'parent_invoice_id' => (int) $return->parent_invoice_id,
            'customer_id' => null,
            'supplier_id' => $return->supplier_id === null ? null : (int) $return->supplier_id,
            'return_date' => $return->invoice_date->toDateString(),
            'created_by' => $return->created_by === null ? null : (int) $return->created_by,
            'notes' => $return->notes,
            'items' => $items,
            'source_invoice_ids' => [(int) $return->parent_invoice_id],
        ];
    }

    private function resolveIdempotentReturn(Invoice $existing, string $requestHash): Invoice
    {
        if ($existing->type !== InvoiceType::PurchaseReturn) {
            throw new DomainException('کلید تکرارپذیری قبلاً برای درخواست برگشت متفاوتی استفاده شده است.');
        }

        if ($existing->idempotency_request_hash !== null) {
            if (! hash_equals($existing->idempotency_request_hash, $requestHash)) {
                throw new DomainException('کلید تکرارپذیری قبلاً برای درخواست برگشت متفاوتی استفاده شده است.');
            }
        } elseif (! hash_equals(
            IdempotencyHasher::hash('purchase.return.draft', $this->persistedDraftPayload($existing)),
            $requestHash,
        )) {
            throw new DomainException('کلید تکرارپذیری قبلاً برای درخواست برگشت متفاوتی استفاده شده است.');
        }

        return $existing->load('items');
    }

    private function assertConfirmedWarehouse(
        Invoice $return,
        int $warehouseId,
        InventoryMovementType $movementType,
    ): void {
        $warehouseIds = InventoryMovement::query()
            ->where('source_type', $return->getMorphClass())
            ->where('source_id', $return->id)
            ->where('movement_type', $movementType)
            ->pluck('warehouse_id')
            ->map(fn ($id): int => (int) $id)
            ->unique();

        if ($warehouseIds->isEmpty()
            || $warehouseIds->count() !== 1
            || ! $warehouseIds->contains($warehouseId)) {
            throw new DomainException('این برگشت قبلاً با انبار دیگری تأیید شده است.');
        }
    }

    /**
     * @return array<int, array{dimension_type_id: int, dimension_value_id: int}>
     */
    private function invoiceCenterPayload(Invoice $invoice, string $typeCode): array
    {
        $valueId = $typeCode === 'cost_center'
            ? $invoice->cost_center_dimension_value_id
            : $invoice->profit_center_dimension_value_id;

        if ($valueId === null) {
            return [];
        }

        $value = DimensionValue::query()
            ->whereKey($valueId)
            ->whereHas('type', fn ($query) => $query->where('code', $typeCode))
            ->first(['id', 'dimension_type_id']);

        return $value === null ? [] : [[
            'dimension_type_id' => $value->dimension_type_id,
            'dimension_value_id' => $value->id,
        ]];
    }
}
