<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountMapping extends Model
{
    protected $fillable = [
        'store_id',
        'account_pack_id',
        'mapping_key',
        'account_id',
        'is_active',
        'effective_from',
        'created_by',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'effective_from' => 'immutable_date',
            'version' => 'integer',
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
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<AccountPack, $this>
     */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(AccountPack::class, 'account_pack_id');
    }
}
