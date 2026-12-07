<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TreasuryVoucherLine extends Model
{
    protected $fillable = [
        'voucher_id',
        'account_id',
        'description',
        'amount',
        'tax_rate',
        'tax_amount',
        'line_total',
        'cost_center_dimension_value_id',
        'profit_center_dimension_value_id',
        'cost_center_code_snapshot',
        'cost_center_name_snapshot',
        'profit_center_code_snapshot',
        'profit_center_name_snapshot',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    /** @return BelongsTo<TreasuryVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(TreasuryVoucher::class, 'voucher_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<DimensionValue, $this> */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'cost_center_dimension_value_id');
    }

    /** @return BelongsTo<DimensionValue, $this> */
    public function profitCenter(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'profit_center_dimension_value_id');
    }
}
