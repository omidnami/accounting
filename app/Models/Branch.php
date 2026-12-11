<?php

namespace App\Models;

use App\Enums\BranchOpeningStatus;
use App\Enums\BranchStatus;
use App\Enums\ValuationMethod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $store_id
 * @property string $code
 * @property string $name
 * @property string|null $phone
 * @property string|null $address
 * @property bool $is_default
 * @property bool $is_active
 * @property BranchStatus $lifecycle_status
 * @property BranchOpeningStatus $opening_status
 * @property ValuationMethod $valuation_method
 * @property CarbonImmutable|null $valuation_locked_at
 * @property CarbonImmutable|null $valuation_method_changed_at
 * @property int|null $valuation_method_changed_by
 * @property int|null $valuation_method_changed_fiscal_year_id
 * @property string|null $valuation_method_change_reason
 * @property bool $allow_presale
 * @property bool $allow_negative_cash
 * @property bool $allow_negative_bank
 * @property int|null $default_supplier_id
 * @property CarbonImmutable|null $activated_on
 * @property int|null $thermal_paper_width
 * @property int|null $thermal_copies
 */
class Branch extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $attributes = [
        'lifecycle_status' => 'active',
        'opening_status' => 'posted',
        'valuation_method' => 'moving_average',
    ];

    protected $fillable = [
        'store_id',
        'code',
        'name',
        'phone',
        'address',
        'is_default',
        'is_active',
        'lifecycle_status',
        'opening_status',
        'valuation_method',
        'valuation_locked_at',
        'valuation_method_changed_at',
        'valuation_method_changed_by',
        'valuation_method_changed_fiscal_year_id',
        'valuation_method_change_reason',
        'allow_presale',
        'allow_negative_cash',
        'allow_negative_bank',
        'default_supplier_id',
        'activated_on',
        'thermal_paper_width',
        'thermal_copies',
        'invoice_print_format',
        'invoice_header_note',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'lifecycle_status' => BranchStatus::class,
            'opening_status' => BranchOpeningStatus::class,
            'valuation_method' => ValuationMethod::class,
            'valuation_locked_at' => 'immutable_datetime',
            'valuation_method_changed_at' => 'immutable_datetime',
            'valuation_method_changed_by' => 'integer',
            'valuation_method_changed_fiscal_year_id' => 'integer',
            'allow_presale' => 'boolean',
            'allow_negative_cash' => 'boolean',
            'allow_negative_bank' => 'boolean',
            'default_supplier_id' => 'integer',
            'activated_on' => 'immutable_date',
            'thermal_paper_width' => 'integer',
            'thermal_copies' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return HasMany<DocumentSequence, $this>
     */
    public function documentSequences(): HasMany
    {
        return $this->hasMany(DocumentSequence::class);
    }

    /**
     * @return HasMany<Warehouse, $this>
     */
    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function valuationMethodChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'valuation_method_changed_by');
    }

    /** @return BelongsTo<FiscalYear, $this> */
    public function valuationMethodChangedFiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class, 'valuation_method_changed_fiscal_year_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function defaultSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'default_supplier_id');
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<JournalEntry, $this>
     */
    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return HasMany<Check, $this>
     */
    public function checks(): HasMany
    {
        return $this->hasMany(Check::class);
    }

    /**
     * @return HasMany<Receipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<InventoryMovement, $this>
     */
    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    /**
     * @return HasMany<InventoryBalance, $this>
     */
    public function inventoryBalances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
