<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DimensionValue extends Model
{
    protected $fillable = [
        'dimension_type_id',
        'store_id',
        'branch_id',
        'branch_scope_id',
        'source_kind',
        'code',
        'name',
        'parent_id',
        'party_id',
        'warehouse_id',
        'treasury_account_id',
        'is_active',
        'valid_from',
        'valid_to',
        'version',
    ];

    protected static function booted(): void
    {
        static::saving(function (DimensionValue $value): void {
            $value->branch_scope_id = $value->branch_id ?? 0;
        });
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<DimensionType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DimensionType::class, 'dimension_type_id');
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<TreasuryAccount, $this>
     */
    public function treasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class);
    }

    /**
     * @return HasMany<JournalEntryLineDimension, $this>
     */
    public function journalEntryLineDimensions(): HasMany
    {
        return $this->hasMany(JournalEntryLineDimension::class, 'dimension_value_id');
    }

    /**
     * @return HasMany<DimensionValue, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
