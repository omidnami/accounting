<?php

namespace App\Services\Purchasing;

use App\Enums\DocumentType;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\AccountingPeriod;
use App\Models\DimensionValue;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\PurchaseAdditionalCost;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AccountingPeriodLockService;
use App\Services\Accounting\DocumentNumberService;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\SettingService;
use App\Services\Audit\AuditLogService;
use App\Services\Inventory\InventoryService;
use App\Services\Inventory\UnitConversionService;
use App\Services\Parties\DocumentPartyRoleService;
use App\Services\Parties\PartySnapshotService;
use App\Support\Decimal;
use App\Support\IdempotencyHasher;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PurchaseService
{
    public function __construct(
        private readonly DocumentNumberService $documentNumbers,
        private readonly InventoryService $inventory,
        private readonly PostingService $posting,
        private readonly SettingService $settings,
        private readonly AccountingPeriodLockService $periods,
        private readonly PartySnapshotService $partySnapshots,
        private readonly DocumentPartyRoleService $documentRoles,
        private readonly UnitConversionService $units,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, mixed>  $additionalCosts
     */
    public function createDraft(
        array $attributes,
        array $items,
        ?string $idempotencyKey = null,
        array $additionalCosts = [],
    ): Invoice {
        $requestPayload = $this->draftRequestPayload($attributes, $items, $additionalCosts);
        $requestHash = IdempotencyHasher::hash('purchase.draft', $requestPayload);

        try {
            return DB::transaction(function () use (
                $attributes,
                $items,
                $idempotencyKey,
                $requestHash,
                $requestPayload,
                $additionalCosts,
            ): Invoice {
                unset($attributes['status']);

                if ($idempotencyKey !== null) {
                    $existing = Invoice::query()
                        ->where('idempotency_key', $idempotencyKey)
                        ->lockForUpdate()
                        ->first();

                    if ($existing) {
                        return $this->resolveIdempotentDraft($existing, $requestHash, $requestPayload);
                    }
                }

                if ($items === []) {
                    throw new DomainException('فاکتور خرید باید حداقل یک قلم داشته باشد.');
                }

                $supplier = Supplier::query()
                    ->with('party')
                    ->findOrFail((int) $attributes['supplier_id']);

                if (! $supplier->is_active || ! $supplier->party?->is_active) {
                    throw new DomainException('تأمین‌کننده انتخاب‌شده فعال نیست.');
                }

                if ((int) $supplier->party->store_id !== (int) $attributes['store_id']) {
                    throw new DomainException('تأمین‌کننده باید متعلق به فروشگاه فاکتور باشد.');
                }

                $this->periods->lockOpenPeriod(
                    (int) $attributes['store_id'],
                    (int) $attributes['branch_id'],
                    (int) $attributes['fiscal_year_id'],
                    (string) $attributes['invoice_date'],
                );

                if (empty($attributes['invoice_number'])) {
                    $attributes['invoice_number'] = $this->documentNumbers->next(
                        (int) $attributes['store_id'],
                        (int) $attributes['branch_id'],
                        (int) $attributes['fiscal_year_id'],
                        DocumentType::PurchaseInvoice,
                    );
                }

                $invoice = Invoice::query()->create([
                    ...$attributes,
                    'idempotency_key' => $idempotencyKey,
                    'idempotency_request_hash' => $requestHash,
                    'type' => InvoiceType::Purchase,
                    'customer_id' => null,
                    'supplier_id' => $supplier->id,
                    'subtotal' => '0.00',
                    'discount_total' => '0.00',
                    'tax_total' => '0.00',
                    'additional_cost_total' => '0.00',
                    'total' => '0.00',
                ]);

                $invoice->forceFill(
                    $this->replaceDraftContents($invoice, $items, $additionalCosts),
                )->save();

                return $invoice->refresh()->load(['items', 'additionalCosts']);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey !== null) {
                $existing = Invoice::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    return $this->resolveIdempotentDraft($existing, $requestHash, $requestPayload);
                }
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, mixed>  $additionalCosts
     */
    public function updateDraft(
        Invoice $purchaseInvoice,
        array $attributes,
        array $items,
        array $additionalCosts = [],
    ): Invoice {
        if ($items === []) {
            throw new DomainException('فاکتور خرید باید حداقل یک قلم داشته باشد.');
        }

        return DB::transaction(function () use (
            $purchaseInvoice,
            $attributes,
            $items,
            $additionalCosts,
        ): Invoice {
            $invoice = Invoice::query()
                ->whereKey($purchaseInvoice->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($invoice->type !== InvoiceType::Purchase
                || $invoice->status !== InvoiceStatus::Draft) {
                throw new DomainException('فقط پیش‌نویس فاکتور خرید قابل ویرایش است.');
            }

            $supplier = Supplier::query()
                ->with('party')
                ->findOrFail((int) $attributes['supplier_id']);

            if (! $supplier->is_active || ! $supplier->party?->is_active) {
                throw new DomainException('تأمین‌کننده انتخاب‌شده فعال نیست.');
            }

            if ((int) $supplier->party->store_id !== (int) $invoice->store_id) {
                throw new DomainException('تأمین‌کننده باید متعلق به فروشگاه فاکتور باشد.');
            }

            $this->periods->lockOpenPeriod(
                (int) $invoice->store_id,
                (int) $invoice->branch_id,
                (int) $invoice->fiscal_year_id,
                (string) $attributes['invoice_date'],
            );

            $updatedAttributes = [
                'store_id' => (int) $invoice->store_id,
                'branch_id' => (int) $invoice->branch_id,
                'fiscal_year_id' => (int) $invoice->fiscal_year_id,
                'supplier_id' => $supplier->id,
                'invoice_number' => $invoice->invoice_number,
                'parent_invoice_id' => $invoice->parent_invoice_id,
                'invoice_date' => (string) $attributes['invoice_date'],
                'due_date' => $attributes['due_date'] ?? null,
                'notes' => $attributes['notes'] ?? null,
                'created_by' => $invoice->created_by,
            ];
            $requestHash = IdempotencyHasher::hash('purchase.draft', $this->draftRequestPayload(
                $updatedAttributes,
                $items,
                $additionalCosts,
            ));
            $totals = $this->replaceDraftContents($invoice, $items, $additionalCosts);

            $invoice->forceFill([
                ...$updatedAttributes,
                ...$totals,
                'idempotency_request_hash' => $requestHash,
            ])->save();

            return $invoice->refresh()->load(['items', 'additionalCosts']);
        }, attempts: 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function supplyDraftSnapshot(Invoice $draft): array
    {
        return [
            'invoice_number' => $draft->invoice_number,
            'sale_invoice_number' => $draft->supplyFor?->invoice_number,
            'supplier_id' => $draft->supplier_id,
            'total' => $draft->total,
            'items' => $draft->items()
                ->get(['product_id', 'quantity', 'unit_price'])
                ->map(fn (InvoiceItem $item): array => [
                    'product_id' => (int) $item->product_id,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                ])
                ->values()
                ->all(),
        ];
    }

    public function recordSupplyDraftDeletion(Invoice $draft, string $reason = 'حذف پیشنویس تأمین'): void
    {
        $this->audit->record(
            'supply_draft_deleted',
            $draft,
            $this->supplyDraftSnapshot($draft),
            [],
            $reason,
        );
    }

    private function deleteSupplyDraft(Invoice $draft, string $reason): void
    {
        $this->recordSupplyDraftDeletion($draft, $reason);
        $draft->delete();
    }

    /**
     * Create or refresh the automatic purchase draft that covers a sales
     * document's stock shortage.
     *
     * @param  array<int, string>  $shortages  product_id => quantity
     */
    public function syncSupplyDraft(
        Invoice $sales,
        array $shortages,
        int $supplierId,
        ?int $createdBy = null,
    ): ?Invoice {
        return DB::transaction(function () use ($sales, $shortages, $supplierId, $createdBy): ?Invoice {
            $sales = Invoice::query()
                ->whereKey($sales->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $existing = Invoice::query()
                ->where('supply_for_invoice_id', $sales->id)
                ->where('is_supply_draft', true)
                ->where('status', InvoiceStatus::Draft)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($shortages === []) {
                foreach ($existing as $draft) {
                    $this->deleteSupplyDraft($draft, 'حذف پیشنویس تأمین پس از رفع کسری');
                }

                return null;
            }

            $supplier = Supplier::query()
                ->with('party')
                ->findOrFail($supplierId);

            if (! $supplier->is_active || ! $supplier->party?->is_active
                || (int) $supplier->party->store_id !== (int) $sales->store_id) {
                throw new DomainException('تأمین‌کنندهٔ پیش‌فرض شعبه معتبر و فعال نیست.');
            }

            $items = [];

            foreach ($shortages as $productId => $quantity) {
                $product = Product::query()->findOrFail((int) $productId);
                $unitPrice = Decimal::isPositive($product->purchase_price)
                    ? $product->purchase_price
                    : (Decimal::isPositive($product->sale_price) ? $product->sale_price : '0.01');

                $items[] = [
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount_amount' => '0',
                    'tax_rate' => $product->tax_rate,
                ];
            }

            $draft = $existing->first();
            $before = $draft === null ? null : $this->supplyDraftSnapshot($draft);
            $attributes = [
                'supplier_id' => $supplier->id,
                'invoice_date' => $sales->invoice_date->toDateString(),
                'due_date' => null,
                'notes' => "پیش‌نویس تأمین برای فروش {$sales->invoice_number}",
                'currency_id' => $sales->currency_id,
                'exchange_rate_snapshot' => $sales->exchange_rate_snapshot ?? 1,
                'cost_center_dimension_value_id' => $sales->cost_center_dimension_value_id,
                'profit_center_dimension_value_id' => $sales->profit_center_dimension_value_id,
            ];

            if ($draft === null) {
                $draft = Invoice::query()->create([
                    'store_id' => $sales->store_id,
                    'branch_id' => $sales->branch_id,
                    'fiscal_year_id' => $sales->fiscal_year_id,
                    'invoice_number' => $this->documentNumbers->next(
                        (int) $sales->store_id,
                        (int) $sales->branch_id,
                        (int) $sales->fiscal_year_id,
                        DocumentType::PurchaseInvoice,
                    ),
                    'supplier_id' => $supplier->id,
                    'invoice_date' => $attributes['invoice_date'],
                    'due_date' => null,
                    'notes' => $attributes['notes'],
                    'currency_id' => $attributes['currency_id'],
                    'exchange_rate_snapshot' => $attributes['exchange_rate_snapshot'],
                    'cost_center_dimension_value_id' => $attributes['cost_center_dimension_value_id'],
                    'profit_center_dimension_value_id' => $attributes['profit_center_dimension_value_id'],
                    'created_by' => $createdBy ?? $sales->created_by,
                    'type' => InvoiceType::Purchase,
                    'customer_id' => null,
                    'is_supply_draft' => true,
                    'supply_for_invoice_id' => $sales->id,
                    'subtotal' => '0.00',
                    'discount_total' => '0.00',
                    'tax_total' => '0.00',
                    'additional_cost_total' => '0.00',
                    'total' => '0.00',
                ]);
            }

            $draft->forceFill([
                ...$attributes,
                'supplier_id' => $supplier->id,
            ])->save();
            $draft->forceFill(
                $this->replaceDraftContents($draft, $items, []),
            )->save();
            $after = $this->supplyDraftSnapshot($draft->refresh());

            if ($before === null) {
                $this->audit->record(
                    'supply_draft_created',
                    $draft,
                    [],
                    $after,
                    "ساخت پیشنویس تأمین برای فروش {$sales->invoice_number}",
                );
            } elseif ($before['total'] !== $after['total']
                || $before['supplier_id'] !== $after['supplier_id']
                || $before['items'] !== $after['items']) {
                $this->audit->record(
                    'supply_draft_updated',
                    $draft,
                    $before,
                    $after,
                    "به‌روزرسانی پیشنویس تأمین برای فروش {$sales->invoice_number}",
                );
            }

            foreach ($existing->skip(1) as $extra) {
                $this->deleteSupplyDraft($extra, 'حذف پیشنویس تأمین تکراری');
            }

            return $draft->refresh()->load('items');
        }, attempts: 3);
    }

    public function reassignSupplyDrafts(Invoice $from, Invoice $to): void
    {
        Invoice::query()
            ->where('supply_for_invoice_id', $from->id)
            ->where('is_supply_draft', true)
            ->where('status', InvoiceStatus::Draft)
            ->update(['supply_for_invoice_id' => $to->id, 'updated_at' => now()]);
    }

    public function deleteDraftSupplyFor(Invoice $sales): void
    {
        Invoice::query()
            ->where('supply_for_invoice_id', $sales->id)
            ->where('is_supply_draft', true)
            ->where('status', InvoiceStatus::Draft)
            ->orderBy('id')
            ->get()
            ->each(fn (Invoice $draft) => $this->deleteSupplyDraft(
                $draft,
                'حذف پیشنویس تأمین مرتبط با فروش',
            ));
    }

    public function confirm(Invoice $invoice, int $warehouseId, User $approver): Invoice
    {
        return DB::transaction(function () use ($invoice, $warehouseId, $approver): Invoice {
            $lockedInvoice = Invoice::query()
                ->whereKey($invoice->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedInvoice->type !== InvoiceType::Purchase) {
                throw new DomainException('فقط فاکتور خرید قابل تأیید با این سرویس است.');
            }

            if ($lockedInvoice->status !== InvoiceStatus::Draft) {
                throw new DomainException('فقط فاکتور خرید پیش‌نویس قابل تأیید است.');
            }

            $lockedInvoice->load(['items', 'additionalCosts', 'branch', 'fiscalYear']);
            $supplier = Supplier::query()
                ->whereKey($lockedInvoice->supplier_id)
                ->lockForUpdate()
                ->first();

            if (! $supplier) {
                throw new DomainException('تأمین‌کننده فاکتور معتبر و فعال نیست.');
            }

            $party = Party::query()
                ->whereKey($supplier->party_id)
                ->lockForUpdate()
                ->first();
            $supplier->setRelation('party', $party);

            if (! $supplier->is_active || ! $party?->is_active) {
                throw new DomainException('تأمین‌کننده فاکتور معتبر و فعال نیست.');
            }

            if ((int) $party->store_id !== (int) $lockedInvoice->store_id) {
                throw new DomainException('تأمین‌کننده باید متعلق به فروشگاه فاکتور باشد.');
            }

            $lockedInvoice->forceFill([
                'party_snapshot' => $this->partySnapshots->capture($party),
            ])->save();

            $period = AccountingPeriod::query()
                ->where('store_id', $lockedInvoice->store_id)
                ->where('fiscal_year_id', $lockedInvoice->fiscal_year_id)
                ->where('starts_on', '<=', $lockedInvoice->invoice_date)
                ->where('ends_on', '>=', $lockedInvoice->invoice_date)
                ->first();

            if (! $period) {
                throw new DomainException('برای تاریخ فاکتور دوره مالی باز پیدا نشد.');
            }

            $warehouse = Warehouse::query()->findOrFail($warehouseId);

            if ((int) $warehouse->store_id !== (int) $lockedInvoice->store_id
                || (int) $warehouse->branch_id !== (int) $lockedInvoice->branch_id) {
                throw new DomainException('انبار باید متعلق به فروشگاه و شعبه فاکتور خرید باشد.');
            }

            $inventoryTotal = '0.00';
            $serviceTotal = '0.00';
            $taxTotal = '0.00';
            $additionalCostTotal = Decimal::normalize(
                $lockedInvoice->additional_cost_total,
                Decimal::MONEY_SCALE,
            );
            $additionalCostRowsTotal = Decimal::normalize(
                (string) $lockedInvoice->additionalCosts->sum('amount'),
                Decimal::MONEY_SCALE,
            );

            if (Decimal::compare(
                $additionalCostTotal,
                $additionalCostRowsTotal,
                Decimal::MONEY_SCALE,
            ) !== 0) {
                throw new DomainException('جمع هزینه‌های جانبی خرید با فاکتور سازگار نیست.');
            }
            $additionalCostAllocations = $this->allocateAdditionalCosts(
                $lockedInvoice->items->sortBy('id')->values(),
                $additionalCostTotal,
            );

            foreach ($lockedInvoice->items->sortBy('product_id')->values() as $item) {
                $product = Product::query()->findOrFail($item->product_id);
                $baseQuantity = $item->base_quantity ?? $item->quantity;
                $baseItemCost = Decimal::subtract(
                    $item->line_total,
                    $item->tax_amount,
                    Decimal::MONEY_SCALE,
                );
                $itemCost = Decimal::add(
                    $baseItemCost,
                    $additionalCostAllocations[$item->id] ?? '0.00',
                    Decimal::MONEY_SCALE,
                );
                $unitCost = Decimal::divide(
                    $itemCost,
                    $baseQuantity,
                    Decimal::UNIT_COST_SCALE,
                );

                if ($product->isStockItem()) {
                    if (! Decimal::isPositive($itemCost)) {
                        throw new DomainException('هزینهٔ ورود انبار نمی‌تواند صفر یا منفی باشد.');
                    }

                    $batch = null;

                    if ($product->track_batches) {
                        $batchNumber = trim((string) $item->purchase_batch_number);

                        if ($batchNumber === '') {
                            throw new DomainException("برای کالای {$product->name} شماره سری ساخت الزامی است.");
                        }

                        $batch = ProductBatch::query()->firstOrCreate(
                            [
                                'product_id' => $product->id,
                                'batch_number' => $batchNumber,
                            ],
                            [
                                'production_date' => null,
                                'expiry_date' => $item->purchase_expiry_date,
                            ],
                        );

                        $incomingExpiry = $item->purchase_expiry_date?->toDateString();
                        $existingExpiry = $batch->expiry_date?->toDateString();

                        if ($existingExpiry !== $incomingExpiry) {
                            throw new DomainException("تاریخ انقضای سری ساخت {$batch->batch_number} با فاکتور سازگار نیست.");
                        }
                    } elseif ($item->purchase_batch_number !== null) {
                        throw new DomainException("برای کالای {$product->name} کنترل سری ساخت فعال نیست.");
                    }

                    $serialNumbers = $item->purchase_serial_numbers ?? [];

                    if ($product->track_serials) {
                        if (count($serialNumbers) !== (int) round((float) $baseQuantity)) {
                            throw new DomainException("تعداد سریال‌های {$product->name} با مقدار پایهٔ خرید برابر نیست.");
                        }
                    } elseif ($serialNumbers !== []) {
                        throw new DomainException("برای کالای {$product->name} کنترل سریال فعال نیست.");
                    }

                    $this->inventory->receive(
                        warehouseId: $warehouseId,
                        productId: $item->product_id,
                        quantity: $baseQuantity,
                        unitCost: $unitCost,
                        movementDate: $lockedInvoice->invoice_date->toDateString(),
                        idempotencyKey: "purchase:{$lockedInvoice->id}:item:{$item->id}:warehouse:{$warehouseId}",
                        movementType: InventoryMovementType::Purchase,
                        source: $lockedInvoice,
                        sourceItem: $item,
                        createdBy: $approver->id,
                        reference: $lockedInvoice->invoice_number,
                        description: 'ورود انبار از فاکتور خرید',
                        exactTotalCost: $itemCost,
                        productBatchId: $batch?->id,
                        serialNumbers: $serialNumbers,
                    );

                    $inventoryTotal = Decimal::add($inventoryTotal, $itemCost, Decimal::MONEY_SCALE);
                } else {
                    if ($item->purchase_batch_number !== null || ($item->purchase_serial_numbers ?? []) !== []) {
                        throw new DomainException('کالای غیرانباری و خدمت اطلاعات ردیابی انبار نمی‌پذیرند.');
                    }

                    $serviceTotal = Decimal::add($serviceTotal, $itemCost, Decimal::MONEY_SCALE);
                }

                $item->forceFill([
                    'unit_cost_snapshot' => $unitCost,
                    'total_cost_snapshot' => $itemCost,
                ])->save();
                $taxTotal = Decimal::add($taxTotal, $item->tax_amount, Decimal::MONEY_SCALE);
            }

            $additionalCostTotal = Decimal::normalize(
                $lockedInvoice->additional_cost_total,
                Decimal::MONEY_SCALE,
            );
            $costCenterDimensions = $this->invoiceCenterPayload($lockedInvoice, 'cost_center');
            $profitCenterDimensions = $this->invoiceCenterPayload($lockedInvoice, 'profit_center');
            $lines = [];

            if (Decimal::isPositive($inventoryTotal)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('inventory', $lockedInvoice->store_id),
                    'debit' => $inventoryTotal,
                    'credit' => '0.00',
                    'description' => 'افزایش موجودی کالا و هزینه‌های خرید',
                    'dimensions' => $costCenterDimensions,
                ];
            }

            if (Decimal::isPositive($serviceTotal)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('services_expense', $lockedInvoice->store_id),
                    'debit' => $serviceTotal,
                    'credit' => '0.00',
                    'description' => 'هزینه خدمات و کالای غیرانباری',
                    'dimensions' => [...$costCenterDimensions, ...$profitCenterDimensions],
                ];
            }

            if (Decimal::isPositive($taxTotal)) {
                $lines[] = [
                    'account_id' => $this->settings->defaultAccountId('vat_receivable', $lockedInvoice->store_id),
                    'debit' => $taxTotal,
                    'credit' => '0.00',
                    'description' => 'مالیات خرید قابل بازیافت',
                ];
            }

            $lines[] = [
                'account_id' => $this->settings->defaultAccountId('accounts_payable', $lockedInvoice->store_id),
                'party_id' => $supplier->party_id,
                'debit' => '0.00',
                'credit' => $lockedInvoice->total,
                'description' => 'بدهی به تأمین‌کننده',
            ];

            $lockedInvoice->captureCurrencySnapshot();
            $lockedInvoice->captureCenterSnapshots();

            $this->posting->post(
                [
                    'store_id' => $lockedInvoice->store_id,
                    'branch_id' => $lockedInvoice->branch_id,
                    'fiscal_year_id' => $lockedInvoice->fiscal_year_id,
                    'accounting_period_id' => $period->id,
                    'entry_date' => $lockedInvoice->invoice_date->toDateString(),
                    'description' => "ثبت خرید {$lockedInvoice->invoice_number}",
                    'source_type' => $lockedInvoice->getMorphClass(),
                    'source_id' => $lockedInvoice->id,
                    'warehouse_id' => $warehouseId,
                    'currency_id' => $lockedInvoice->currency_id,
                    'exchange_rate_snapshot' => $lockedInvoice->exchange_rate_snapshot ?? 1,
                    'created_by' => $approver->id,
                ],
                $lines,
                $approver,
            );

            $this->documentRoles->capture(
                $lockedInvoice,
                $supplier->party,
                'supplier',
                $lockedInvoice->invoice_date->toDateString(),
                $approver->id,
            );

            $lockedInvoice->confirmDocument();

            return $lockedInvoice->refresh()->load(['items', 'additionalCosts', 'supplier.party']);
        }, attempts: 3);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, mixed>  $additionalCosts
     * @return array{subtotal: string, discount_total: string, tax_total: string, additional_cost_total: string, total: string}
     */
    private function replaceDraftContents(
        Invoice $invoice,
        array $items,
        array $additionalCosts,
    ): array {
        if ($items === []) {
            throw new DomainException('فاکتور خرید باید حداقل یک قلم داشته باشد.');
        }

        $invoice->items()->delete();
        $invoice->additionalCosts()->delete();

        $subtotal = '0.00';
        $discountTotal = '0.00';
        $taxTotal = '0.00';
        $total = '0.00';
        $normalizedAdditionalCosts = $this->normalizedAdditionalCosts($additionalCosts);

        foreach ($normalizedAdditionalCosts as $index => $cost) {
            $invoice->additionalCosts()->create([
                'description' => $cost['description'],
                'amount' => $cost['amount'],
                'sort_order' => $index + 1,
            ]);
        }

        foreach (array_values($items) as $index => $item) {
            $product = Product::query()->findOrFail((int) $item['product_id']);

            if (! $product->is_active) {
                throw new DomainException('کالای انتخاب‌شده غیرفعال است.');
            }

            if ($product->variants()->exists()) {
                throw new DomainException('کالای والد تنوع موجودی مستقل ندارد؛ یکی از تنوع‌ها را انتخاب کنید.');
            }

            $quantity = Decimal::normalize($item['quantity'], Decimal::QUANTITY_SCALE);
            $unit = $this->units->resolve(
                $product,
                isset($item['unit_of_measure_id']) && $item['unit_of_measure_id'] !== ''
                    ? (int) $item['unit_of_measure_id']
                    : null,
                'purchase',
                $quantity,
            );

            if (! Decimal::isPositive($quantity)) {
                throw new DomainException('مقدار هر قلم خرید باید بزرگ‌تر از صفر باشد.');
            }

            $unitPrice = Decimal::normalize($item['unit_price'], Decimal::MONEY_SCALE);

            if (! Decimal::isPositive($unitPrice)) {
                throw new DomainException('قیمت واحد هر قلم خرید باید بزرگ‌تر از صفر باشد.');
            }

            $gross = Decimal::multiply($quantity, $unitPrice, Decimal::MONEY_SCALE);
            $discount = Decimal::normalize(
                $item['discount_amount'] ?? 0,
                Decimal::MONEY_SCALE,
            );

            if (Decimal::compare($discount, '0', Decimal::MONEY_SCALE) < 0) {
                throw new DomainException('تخفیف ردیف نمی‌تواند منفی باشد.');
            }

            if (Decimal::compare($discount, $gross, Decimal::MONEY_SCALE) > 0) {
                throw new DomainException('تخفیف ردیف نمی‌تواند از مبلغ ردیف بیشتر باشد.');
            }

            $taxRate = Decimal::normalize(
                $item['tax_rate'] ?? $product->tax_rate,
                Decimal::MONEY_SCALE,
            );

            if (Decimal::compare($taxRate, '0', Decimal::MONEY_SCALE) < 0
                || Decimal::compare($taxRate, '100', Decimal::MONEY_SCALE) > 0) {
                throw new DomainException('نرخ مالیات باید بین صفر و صد درصد باشد.');
            }

            $taxable = Decimal::subtract($gross, $discount, Decimal::MONEY_SCALE);
            $taxAmount = Decimal::divide(
                Decimal::multiply($taxable, $taxRate, 4),
                '100',
                Decimal::MONEY_SCALE,
            );
            $lineTotal = Decimal::add($taxable, $taxAmount, Decimal::MONEY_SCALE);

            $invoice->items()->create([
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'unit' => $unit['unit_name_snapshot'],
                'unit_of_measure_id' => $unit['unit_of_measure_id'],
                'unit_name_snapshot' => $unit['unit_name_snapshot'],
                'conversion_factor_snapshot' => $unit['conversion_factor_snapshot'],
                'quantity' => $quantity,
                'base_quantity' => $unit['base_quantity'],
                'unit_price' => $unitPrice,
                'discount_amount' => $discount,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'line_total' => $lineTotal,
                'sort_order' => $index + 1,
                'purchase_batch_number' => $item['batch_number'] ?? null,
                'purchase_expiry_date' => $item['expiry_date'] ?? null,
                'purchase_serial_numbers' => $item['serial_numbers'] ?? null,
            ]);

            $subtotal = Decimal::add($subtotal, $gross, Decimal::MONEY_SCALE);
            $discountTotal = Decimal::add($discountTotal, $discount, Decimal::MONEY_SCALE);
            $taxTotal = Decimal::add($taxTotal, $taxAmount, Decimal::MONEY_SCALE);
            $total = Decimal::add($total, $lineTotal, Decimal::MONEY_SCALE);
        }

        $additionalCostTotal = array_reduce(
            $normalizedAdditionalCosts,
            fn (string $sum, array $cost): string => Decimal::add(
                $sum,
                $cost['amount'],
                Decimal::MONEY_SCALE,
            ),
            '0.00',
        );

        return [
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'tax_total' => $taxTotal,
            'additional_cost_total' => $additionalCostTotal,
            'total' => Decimal::add($total, $additionalCostTotal, Decimal::MONEY_SCALE),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, mixed>  $additionalCosts
     * @return array<string, mixed>
     */
    private function draftRequestPayload(
        array $attributes,
        array $items,
        array $additionalCosts,
    ): array {
        $canonicalItems = collect($items)
            ->map(fn (array $item): array => [
                'product_id' => (int) $item['product_id'],
                'unit_of_measure_id' => isset($item['unit_of_measure_id']) && $item['unit_of_measure_id'] !== ''
                    ? (int) $item['unit_of_measure_id']
                    : null,
                'quantity' => Decimal::normalize($item['quantity'], Decimal::QUANTITY_SCALE),
                'unit_price' => Decimal::normalize($item['unit_price'], Decimal::MONEY_SCALE),
                'discount_amount' => Decimal::normalize($item['discount_amount'] ?? 0, Decimal::MONEY_SCALE),
                'tax_rate' => isset($item['tax_rate'])
                    ? Decimal::normalize($item['tax_rate'], Decimal::MONEY_SCALE)
                    : null,
                'batch_number' => $item['batch_number'] ?? null,
                'expiry_date' => isset($item['expiry_date'])
                    ? CarbonImmutable::parse($item['expiry_date'])->toDateString()
                    : null,
                'serial_numbers' => array_values((array) ($item['serial_numbers'] ?? [])),
            ])
            ->values()
            ->all();

        $invoiceNumber = empty($attributes['invoice_number'])
            ? null
            : (string) $attributes['invoice_number'];

        return [
            'store_id' => (int) $attributes['store_id'],
            'branch_id' => (int) $attributes['branch_id'],
            'fiscal_year_id' => (int) $attributes['fiscal_year_id'],
            'supplier_id' => (int) $attributes['supplier_id'],
            'invoice_number' => $invoiceNumber,
            'parent_invoice_id' => isset($attributes['parent_invoice_id'])
                ? (int) $attributes['parent_invoice_id']
                : null,
            'invoice_date' => CarbonImmutable::parse($attributes['invoice_date'])->toDateString(),
            'due_date' => isset($attributes['due_date'])
                ? CarbonImmutable::parse($attributes['due_date'])->toDateString()
                : null,
            'notes' => $attributes['notes'] ?? null,
            'created_by' => isset($attributes['created_by']) ? (int) $attributes['created_by'] : null,
            'items' => $canonicalItems,
            'additional_costs' => $this->normalizedAdditionalCosts($additionalCosts),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function persistedDraftPayload(Invoice $invoice): array
    {
        $items = $invoice->items()->get()->map(fn (InvoiceItem $item): array => [
            'product_id' => (int) $item->product_id,
            'unit_of_measure_id' => $item->unit_of_measure_id,
            'quantity' => Decimal::normalize($item->quantity, Decimal::QUANTITY_SCALE),
            'unit_price' => Decimal::normalize($item->unit_price, Decimal::MONEY_SCALE),
            'discount_amount' => Decimal::normalize($item->discount_amount, Decimal::MONEY_SCALE),
            'tax_rate' => Decimal::normalize($item->tax_rate, Decimal::MONEY_SCALE),
            'batch_number' => $item->purchase_batch_number,
            'expiry_date' => $item->purchase_expiry_date?->toDateString(),
            'serial_numbers' => $item->purchase_serial_numbers ?? [],
        ])->values()->all();

        $additionalCosts = $invoice->additionalCosts()->get()
            ->map(fn (PurchaseAdditionalCost $cost): array => [
                'description' => $cost->description,
                'amount' => Decimal::normalize($cost->amount, Decimal::MONEY_SCALE),
            ])->values()->all();

        return [
            'store_id' => (int) $invoice->store_id,
            'branch_id' => (int) $invoice->branch_id,
            'fiscal_year_id' => (int) $invoice->fiscal_year_id,
            'supplier_id' => (int) $invoice->supplier_id,
            'invoice_number' => $invoice->invoice_number,
            'parent_invoice_id' => $invoice->parent_invoice_id === null ? null : (int) $invoice->parent_invoice_id,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'notes' => $invoice->notes,
            'created_by' => $invoice->created_by === null ? null : (int) $invoice->created_by,
            'items' => $items,
            'additional_costs' => $additionalCosts,
        ];
    }

    /**
     * @param  array<string, mixed>  $requestPayload
     */
    private function resolveIdempotentDraft(
        Invoice $invoice,
        string $requestHash,
        array $requestPayload,
    ): Invoice {
        if ($invoice->type !== InvoiceType::Purchase) {
            throw new DomainException('کلید تکرارپذیری قبلاً برای درخواست متفاوتی استفاده شده است.');
        }

        if ($invoice->idempotency_request_hash !== null) {
            if (! hash_equals($invoice->idempotency_request_hash, $requestHash)) {
                throw new DomainException('کلید تکرارپذیری قبلاً برای درخواست متفاوتی استفاده شده است.');
            }
        } else {
            $persistedPayload = $this->persistedDraftPayload($invoice);

            if ($requestPayload['invoice_number'] === null) {
                $persistedPayload['invoice_number'] = null;
            }

            foreach ($requestPayload['items'] as $index => $item) {
                if ($item['tax_rate'] === null) {
                    $persistedPayload['items'][$index]['tax_rate'] = null;
                }
            }

            if (! hash_equals(
                IdempotencyHasher::hash('purchase.draft', $persistedPayload),
                $requestHash,
            )) {
                throw new DomainException('کلید تکرارپذیری قبلاً برای درخواست متفاوتی استفاده شده است.');
            }
        }

        return $invoice->load(['items', 'additionalCosts']);
    }

    /**
     * @param  array<int, mixed>  $costs
     * @return array<int, array{description: string, amount: string}>
     */
    private function normalizedAdditionalCosts(array $costs): array
    {
        return collect($costs)->map(function (mixed $cost): array {
            if (! is_array($cost) || trim((string) ($cost['description'] ?? '')) === '') {
                throw new DomainException('شرح هزینهٔ جانبی خرید الزامی است.');
            }

            $amount = Decimal::normalize($cost['amount'] ?? 0, Decimal::MONEY_SCALE);

            if (! Decimal::isPositive($amount)) {
                throw new DomainException('مبلغ هزینهٔ جانبی خرید باید بزرگ‌تر از صفر باشد.');
            }

            return [
                'description' => trim((string) $cost['description']),
                'amount' => $amount,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, InvoiceItem>  $items
     * @return array<int, string>
     */
    private function allocateAdditionalCosts($items, string $total): array
    {
        if (Decimal::isZero($total)) {
            return [];
        }

        $weights = $items->mapWithKeys(fn (InvoiceItem $item): array => [
            $item->id => Decimal::subtract(
                $item->line_total,
                $item->tax_amount,
                Decimal::MONEY_SCALE,
            ),
        ]);
        $weightTotal = $weights->reduce(
            fn (string $sum, string $weight): string => Decimal::add($sum, $weight, Decimal::MONEY_SCALE),
            '0.00',
        );

        if (! Decimal::isPositive($weightTotal)) {
            throw new DomainException('مبنای تخصیص هزینهٔ جانبی خرید معتبر نیست.');
        }

        $allocations = [];
        $remaining = $total;
        $lastId = $items->last()->id;

        foreach ($weights as $itemId => $weight) {
            if ($itemId === $lastId) {
                $allocations[$itemId] = $remaining;
                break;
            }

            $allocation = Decimal::divide(
                Decimal::multiply($total, $weight, 4),
                $weightTotal,
                Decimal::MONEY_SCALE,
            );
            $allocations[$itemId] = $allocation;
            $remaining = Decimal::subtract($remaining, $allocation, Decimal::MONEY_SCALE);
        }

        return $allocations;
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
