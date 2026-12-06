<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Module extends Model
{
    protected $fillable = [
        'code',
        'label',
        'is_core',
        'is_active',
        'source_key',
        'current_version_id',
    ];

    protected function casts(): array
    {
        return [
            'is_core' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<ModuleVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(ModuleVersion::class);
    }

    /** @return BelongsTo<ModuleVersion, $this> */
    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(ModuleVersion::class, 'current_version_id');
    }

    /** @return HasMany<StoreModule, $this> */
    public function storeModules(): HasMany
    {
        return $this->hasMany(StoreModule::class);
    }
}
