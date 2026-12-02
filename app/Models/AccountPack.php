<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountPack extends Model
{
    protected $fillable = [
        'code',
        'version',
        'name',
        'is_system',
        'is_active',
        'manifest_hash',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<AccountPackItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(AccountPackItem::class);
    }

    /**
     * @return HasMany<AccountMapping, $this>
     */
    public function mappings(): HasMany
    {
        return $this->hasMany(AccountMapping::class);
    }

    public function label(): string
    {
        return $this->code.'@'.$this->version;
    }
}
