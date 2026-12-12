<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $transfer_date
 * @property CarbonImmutable|null $dispatched_at
 * @property CarbonImmutable|null $received_at
 * @property CarbonImmutable|null $reversal_requested_at
 * @property CarbonImmutable|null $reversal_source_approved_at
 * @property CarbonImmutable|null $reversal_destination_approved_at
 * @property CarbonImmutable|null $reversed_at
 * @property string $status
 * @property int|null $destination_branch_id
 * @property-read Collection<int, InventoryTransferReceipt> $receipts
 * @property-read Collection<int, InventoryTransferDiscrepancy> $discrepancies
 */
class InventoryTransfer extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    private bool $completionAuthorized = false;

    protected $fillable = [
        'store_id',
        'branch_id',
        'destination_branch_id',
        'source_warehouse_id',
        'destination_warehouse_id',
        'product_id',
        'fiscal_year_id',
        'accounting_period_id',
        'transfer_number',
        'status',
        'transfer_date',
        'quantity',
        'unit_cost',
        'total_cost',
        'reference',
        'notes',
        'dispatched_at',
        'dispatched_by',
        'received_at',
        'received_by',
        'source_journal_entry_id',
        'reversal_requested_at',
        'reversal_requested_by',
        'reversal_reason',
        'reversal_source_approved_at',
        'reversal_source_approved_by',
        'reversal_destination_approved_at',
        'reversal_destination_approved_by',
        'reversed_at',
        'reversal_journal_entry_id',
        'idempotency_key',
        'idempotency_request_hash',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'transfer_date' => 'immutable_date',
            'dispatched_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'reversal_requested_at' => 'immutable_datetime',
            'reversal_source_approved_at' => 'immutable_datetime',
            'reversal_destination_approved_at' => 'immutable_datetime',
            'reversed_at' => 'immutable_datetime',
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'total_cost' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function destinationBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<InventoryTransferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryTransferItem::class);
    }

    /** @return BelongsTo<FiscalYear, $this> */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /** @return BelongsTo<AccountingPeriod, $this> */
    public function accountingPeriod(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function dispatcher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function sourceJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'source_journal_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reversalRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversal_requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reversalSourceApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversal_source_approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reversalDestinationApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversal_destination_approved_by');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    /** @return HasMany<InventoryTransferReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(InventoryTransferReceipt::class);
    }

    /** @return HasMany<InventoryTransferDiscrepancy, $this> */
    public function discrepancies(): HasMany
    {
        return $this->hasMany(InventoryTransferDiscrepancy::class);
    }

    public function recordDispatch(JournalEntry $entry, User $actor): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'status' => 'in_transit',
                'dispatched_at' => now(),
                'dispatched_by' => $actor->id,
                'source_journal_entry_id' => $entry->id,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordReceipt(User $actor): self
    {
        $remaining = $this->items()
            ->whereRaw('received_quantity + discrepancy_quantity < quantity')
            ->exists();
        $status = $remaining ? 'partially_received' : 'received';
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'status' => $status,
                'received_at' => $status === 'received' ? now() : $this->received_at,
                'received_by' => $status === 'received' ? $actor->id : $this->received_by,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordDiscrepancy(User $actor): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'status' => 'discrepancy',
                'received_at' => now(),
                'received_by' => $actor->id,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordReversalRequest(string $reason, User $actor): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'reversal_requested_at' => now(),
                'reversal_requested_by' => $actor->id,
                'reversal_reason' => $reason,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function approveReversal(string $side, User $actor): self
    {
        if (! in_array($side, ['source', 'destination'], true)) {
            throw new DomainException('سمت تأیید ابطال انتقال معتبر نیست.');
        }

        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                "reversal_{$side}_approved_at" => now(),
                "reversal_{$side}_approved_by" => $actor->id,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordReversal(JournalEntry $entry, User $actor): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'status' => 'reversed',
                'reversed_at' => now(),
                'reversal_journal_entry_id' => $entry->id,
                'received_by' => $actor->id,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    public function recordCostSnapshot(?string $unitCost, string $totalCost): self
    {
        $this->completionAuthorized = true;

        try {
            $this->forceFill([
                'unit_cost' => $unitCost,
                'total_cost' => $totalCost,
            ])->save();
        } finally {
            $this->completionAuthorized = false;
        }

        return $this;
    }

    protected static function booted(): void
    {
        static::updating(function (InventoryTransfer $transfer): void {
            if (! $transfer->completionAuthorized) {
                throw new DomainException('سند انتقال انبار قابل ویرایش نیست.');
            }
        });

        static::deleting(function (): void {
            throw new DomainException('سند انتقال انبار قابل حذف نیست.');
        });
    }
}
