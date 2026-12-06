<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $store_id
 * @property int $account_pack_id
 * @property CarbonImmutable|null $applied_at
 * @property int|null $applied_by
 * @property bool $is_active
 * @property-read AccountPack $pack
 */
class StoreAccountPack extends Model
{
    protected $fillable = [
        'store_id',
        'account_pack_id',
        'applied_at',
        'applied_by',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'applied_at' => 'datetime',
            'is_active' => 'boolean',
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
     * @return BelongsTo<AccountPack, $this>
     */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(AccountPack::class, 'account_pack_id');
    }
}
