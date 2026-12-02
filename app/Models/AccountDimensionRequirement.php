<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountDimensionRequirement extends Model
{
    protected $fillable = [
        'account_id',
        'store_id',
        'dimension_type_id',
        'required',
        'default_dimension_value_id',
        'version',
        'effective_from',
        'effective_to',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'required' => 'boolean',
            'version' => 'integer',
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<DimensionType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DimensionType::class, 'dimension_type_id');
    }
}
