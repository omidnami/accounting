<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountPackItem extends Model
{
    protected $fillable = [
        'account_pack_id',
        'item_key',
        'code',
        'name',
        'type',
        'level',
        'parent_code',
        'normal_balance',
        'requires_party',
        'is_contra',
        'posting_policy',
        'is_optional',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'requires_party' => 'boolean',
            'is_contra' => 'boolean',
            'is_optional' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<AccountPack, $this>
     */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(AccountPack::class, 'account_pack_id');
    }
}
