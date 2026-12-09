<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\JournalEntryStatus;
use App\Services\Accounting\CurrencyService;
use App\Services\Parties\PartySnapshotService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property InvoiceType $type
 * @property InvoiceStatus $status
 * @property CarbonImmutable $invoice_date
 * @property CarbonImmutable|null $due_date
 * @property array<string, mixed>|null $party_snapshot
 */
class Invoice extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    private bool $statusTransitionAuthorized = false;

    protected $attributes = [
        'status' => 'draft',
    ];

    protected $fillable = [
        'store_id',
        'branch_id',
        'fiscal_year_id',
        'invoice_number',
        'idempotency_key',
        'idempotency_request_hash',
        'party_snapshot',
        'type',
        'invoice_date',
        'due_date',
        'customer_id',
        'supplier_id',
        'parent_invoice_id',
        'source_quotation_id',
        'is_supply_draft',
        'supply_for_invoice_id',
        'warehouse_id',
        'currency_id',
        'cost_center_dimension_value_id',
        'profit_center_dimension_value_id',
        'cost_center_code_snapshot',
        'cost_center_name_snapshot',
        'profit_center_code_snapshot',
        'profit_center_name_snapshot',
        'exchange_rate_snapshot',
        'original_total',
        'base_total',
        'subtotal',
        'discount_total',
        'tax_total',
        'additional_cost_total',
        'total',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'party_snapshot' => 'array',
            'is_supply_draft' => 'boolean',
            'type' => InvoiceType::class,
            'status' => InvoiceStatus::class,
            'invoice_date' => 'immutable_date',
            'due_date' => 'immutable_date',
            'exchange_rate_snapshot' => 'decimal:8',
            'original_total' => 'decimal:4',
            'base_total' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'additional_cost_total' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function captureCenterSnapshots(): void
    {
        $costCenter = $this->costCenter()->first();
        $profitCenter = $this->profitCenter()->first();

        $this->forceFill([
            'cost_center_code_snapshot' => $costCenter?->code,
            'cost_center_name_snapshot' => $costCenter?->name,
            'profit_center_code_snapshot' => $profitCenter?->code,
            'profit_center_name_snapshot' => $profitCenter?->name,
        ])->save();
    }

    public function captureCurrencySnapshot(): void
    {
        $store = $this->store()->firstOrFail();
        $service = app(CurrencyService::class);
        $base = $service->baseCurrency($store);
        $currency = $this->currency_id !== null
            ? Currency::query()->findOrFail($this->currency_id)
            : $base;

        if ($currency->is($base)) {
            $snapshot = $service->snapshot($this->total, $currency, $store, $this->invoice_date);
        } else {
            if (! $currency->is_active) {
                throw new DomainException('ارز فاکتور فعال نیست.');
            }

            $rate = $service->latestRateToBase($currency, $store, $this->invoice_date)
                ?? Decimal::normalize($this->exchange_rate_snapshot ?? 0, 8);

            if (! Decimal::isPositive($rate)) {
                throw new DomainException('برای فاکتور ارزی، نرخ تسعیر معتبر الزامی است.');
            }

            $baseTotal = Decimal::normalize($this->total, Decimal::MONEY_SCALE);
            $snapshot = [
                'currency_id' => $currency->id,
                'exchange_rate_snapshot' => $rate,
                'original_amount' => Decimal::divide($baseTotal, $rate, 4),
                'base_amount' => $baseTotal,
            ];
        }

        $this->forceFill([
            'currency_id' => $snapshot['currency_id'],
            'exchange_rate_snapshot' => $snapshot['exchange_rate_snapshot'],
            'original_total' => $snapshot['original_amount'],
            'base_total' => $snapshot['base_amount'],
        ])->save();
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'cost_center_dimension_value_id');
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function profitCenter(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'profit_center_dimension_value_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parentInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_invoice_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function childInvoices(): HasMany
    {
        return $this->hasMany(self::class, 'parent_invoice_id');
    }

    /** @return BelongsTo<self, $this> */
    public function sourceQuotation(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_quotation_id');
    }

    /** @return HasMany<self, $this> */
    public function convertedInvoices(): HasMany
    {
        return $this->hasMany(self::class, 'source_quotation_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<self, $this> */
    public function supplyFor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supply_for_invoice_id');
    }

    /** @return HasMany<self, $this> */
    public function supplyDrafts(): HasMany
    {
        return $this->hasMany(self::class, 'supply_for_invoice_id');
    }

    /**
     * @return HasMany<InvoiceItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<PurchaseAdditionalCost, $this>
     */
    public function additionalCosts(): HasMany
    {
        return $this->hasMany(PurchaseAdditionalCost::class)->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'invoice_items')
            ->withPivot([
                'quantity',
                'unit_price',
                'discount_amount',
                'tax_rate',
                'tax_amount',
                'line_total',
            ])
            ->withTimestamps();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function paymentAllocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * @return HasMany<ReceiptAllocation, $this>
     */
    public function receiptAllocations(): HasMany
    {
        return $this->hasMany(ReceiptAllocation::class);
    }

    /** @return HasMany<TreasuryNettingLine, $this> */
    public function nettingLines(): HasMany
    {
        return $this->hasMany(TreasuryNettingLine::class);
    }

    /** @return HasMany<ReturnRefund, $this> */
    public function customerRefunds(): HasMany
    {
        return $this->hasMany(ReturnRefund::class, 'original_invoice_id')->where('direction', 'customer');
    }

    /** @return HasMany<ReturnRefund, $this> */
    public function supplierRefunds(): HasMany
    {
        return $this->hasMany(ReturnRefund::class, 'original_invoice_id')->where('direction', 'supplier');
    }

    /** @return HasOne<InvoiceVoid, $this> */
    public function voidRecord(): HasOne
    {
        return $this->hasOne(InvoiceVoid::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function partyIdentity(): array
    {
        $party = in_array($this->type, [InvoiceType::Sales, InvoiceType::SalesReturn], true)
            ? $this->customer?->party
            : $this->supplier?->party;

        return app(PartySnapshotService::class)->resolve($this->party_snapshot, $party);
    }

    protected static function booted(): void
    {
        static::saving(function (Invoice $invoice): void {
            if (in_array($invoice->type, [
                InvoiceType::Purchase,
                InvoiceType::PurchaseReturn,
            ], true)) {
                if (($invoice->supplier_id === null
                    && ! ($invoice->is_supply_draft && $invoice->status === InvoiceStatus::Draft))
                    || $invoice->customer_id !== null) {
                    throw new DomainException('فاکتور خرید یا برگشت خرید باید فقط به تأمین‌کننده متصل باشد.');
                }
            } elseif ($invoice->customer_id === null || $invoice->supplier_id !== null) {
                throw new DomainException('فاکتور فروش یا پیش‌فاکتور باید فقط به مشتری متصل باشد.');
            }

            if (! $invoice->exists) {
                return;
            }

            $previous = $invoice->getRawOriginal('status');

            if ($previous === null) {
                return;
            }

            $previousStatus = InvoiceStatus::from($previous);
            $dirty = array_keys($invoice->getDirty());

            if ($invoice->isDirty('status') && ! $invoice->statusTransitionAuthorized) {
                throw new DomainException('تغییر وضعیت فاکتور فقط از مسیر سرویس دامنه مجاز است.');
            }

            if ($previousStatus === InvoiceStatus::Draft) {
                return;
            }

            if (array_diff($dirty, ['status']) !== []) {
                throw new DomainException('فاکتور پس از پیش‌نویس قابل ویرایش نیست.');
            }
        });

        static::deleting(function (Invoice $invoice): void {
            if ($invoice->status !== InvoiceStatus::Draft) {
                throw new DomainException('فقط فاکتور پیش‌نویس قابل حذف است.');
            }
        });
    }

    public function cancelDraft(): self
    {
        if (! $this->exists || $this->status !== InvoiceStatus::Draft) {
            throw new DomainException('فقط سند پیش‌نویس قابل لغو است.');
        }

        $this->transitionStatusTo(InvoiceStatus::Cancelled);

        return $this;
    }

    public function confirmDocument(): self
    {
        if (! $this->exists || $this->status !== InvoiceStatus::Draft) {
            throw new DomainException('فقط فاکتور پیش‌نویس قابل تأیید است.');
        }

        $hasPostedEntry = JournalEntry::query()
            ->where('source_type', $this->getMorphClass())
            ->where('source_id', $this->getKey())
            ->where('status', JournalEntryStatus::Posted)
            ->exists();

        if (! $hasPostedEntry) {
            throw new DomainException('فاکتور بدون سند حسابداری ثبت‌شده قابل تأیید نیست.');
        }

        if ($this->party_snapshot === null) {
            throw new DomainException('پیش از تأیید نهایی، هویت طرف‌حساب فاکتور باید snapshot شود.');
        }

        $this->transitionStatusTo(InvoiceStatus::Confirmed);

        return $this;
    }

    public function markReversed(): self
    {
        $this->transitionStatusTo(InvoiceStatus::Reversed);

        return $this;
    }

    public function syncSettlementStatus(): self
    {
        $settled = '0.00';
        $settlementRows = $this->type === InvoiceType::Sales
            ? ReceiptAllocation::query()
                ->join('receipts', 'receipts.id', '=', 'receipt_allocations.receipt_id')
                ->where('receipt_allocations.invoice_id', $this->id)
                ->where('receipts.status', 'confirmed')
            : PaymentAllocation::query()
                ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
                ->where('payment_allocations.invoice_id', $this->id)
                ->where('payments.status', 'confirmed');

        foreach ($settlementRows
            ->select([
                $this->type === InvoiceType::Sales
                    ? 'receipt_allocations.amount as amount'
                    : 'payment_allocations.amount as amount',
            ])
            ->orderBy(
                $this->type === InvoiceType::Sales
                    ? 'receipt_allocations.id'
                    : 'payment_allocations.id',
            )
            ->lockForUpdate()
            ->get() as $allocation) {
            $settled = Decimal::add($settled, $allocation->amount, Decimal::MONEY_SCALE);
        }

        $returned = '0.00';
        $returnRows = self::query()
            ->where('parent_invoice_id', $this->id)
            ->where('type', $this->type === InvoiceType::Sales
                ? InvoiceType::SalesReturn
                : InvoiceType::PurchaseReturn)
            ->where('status', InvoiceStatus::Confirmed)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['total']);

        foreach ($returnRows as $return) {
            $returned = Decimal::add($returned, $return->total, Decimal::MONEY_SCALE);
        }

        $netted = (string) TreasuryNettingLine::query()
            ->where('invoice_id', $this->id)
            ->where('side', $this->type === InvoiceType::Sales ? 'receivable' : 'payable')
            ->whereHas('batch', fn ($query) => $query->where('status', 'posted'))
            ->lockForUpdate()
            ->sum('amount');

        $remaining = Decimal::subtract($this->total, $settled, 2);
        $remaining = Decimal::subtract($remaining, $returned, 2);
        $remaining = Decimal::subtract($remaining, $netted, 2);

        $hasSettlement = Decimal::isPositive($settled) || Decimal::isPositive($netted);

        $status = Decimal::compare($returned, $this->total, 2) >= 0
            ? InvoiceStatus::Reversed
            : (Decimal::compare($remaining, '0', 2) <= 0
                ? InvoiceStatus::Paid
                : ($hasSettlement
                    ? InvoiceStatus::PartiallyPaid
                    : InvoiceStatus::Confirmed));
        $this->transitionStatusTo($status);

        return $this;
    }

    private function transitionStatusTo(InvoiceStatus $status): void
    {
        if ($status === $this->status) {
            return;
        }

        if (! $this->isAllowedStatusTransition($this->status, $status)) {
            throw new DomainException('گذار وضعیت فاکتور مجاز نیست.');
        }

        $this->statusTransitionAuthorized = true;

        try {
            $this->status = $status;
            $this->save();
        } finally {
            $this->statusTransitionAuthorized = false;
        }
    }

    private function isAllowedStatusTransition(
        InvoiceStatus $from,
        InvoiceStatus $to,
    ): bool {
        return in_array([$from, $to], [
            [InvoiceStatus::Draft, InvoiceStatus::Confirmed],
            [InvoiceStatus::Draft, InvoiceStatus::Cancelled],
            [InvoiceStatus::Confirmed, InvoiceStatus::PartiallyPaid],
            [InvoiceStatus::Confirmed, InvoiceStatus::Paid],
            [InvoiceStatus::Confirmed, InvoiceStatus::Reversed],
            [InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid],
            [InvoiceStatus::PartiallyPaid, InvoiceStatus::Confirmed],
            [InvoiceStatus::PartiallyPaid, InvoiceStatus::Reversed],
            [InvoiceStatus::Paid, InvoiceStatus::Reversed],
            [InvoiceStatus::Paid, InvoiceStatus::PartiallyPaid],
            [InvoiceStatus::Paid, InvoiceStatus::Confirmed],
        ], true);
    }
}
