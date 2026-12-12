<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<int, string>|null $roles
 * @property string $type
 * @property string|null $route_name
 */
class MenuItem extends Model
{
    protected $fillable = [
        'store_id',
        'module_id',
        'code',
        'label',
        'type',
        'icon_key',
        'route_name',
        'is_active',
        'permission_logic',
        'roles',
        'source_version',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'roles' => 'array',
            'source_version' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Module, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    /** @return HasMany<MenuItemPlacement, $this> */
    public function placements(): HasMany
    {
        return $this->hasMany(MenuItemPlacement::class);
    }

    /** @return HasMany<MenuItemPermission, $this> */
    public function permissions(): HasMany
    {
        return $this->hasMany(MenuItemPermission::class);
    }
}
