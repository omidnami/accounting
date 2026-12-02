<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PartyRole extends Model
{
    protected $fillable = [
        'store_id',
        'store_scope_id',
        'code',
        'name',
        'module_code',
        'is_system',
        'is_active',
        'profile_schema_json',
        'version',
    ];

    protected static function booted(): void
    {
        static::saving(function (PartyRole $role): void {
            $role->store_scope_id = $role->store_id ?? 0;
        });
    }

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'profile_schema_json' => 'array',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<PartyRoleEntityType, $this>
     */
    public function entityTypes(): HasMany
    {
        return $this->hasMany(PartyRoleEntityType::class);
    }

    /**
     * @return HasMany<PartyRoleAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(PartyRoleAssignment::class);
    }
}
