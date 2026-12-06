<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string, mixed> $manifest_json
 * @property CarbonImmutable|null $released_at
 */
class ModuleVersion extends Model
{
    protected $fillable = [
        'module_id',
        'version',
        'provider_class',
        'core_constraint',
        'manifest_json',
        'manifest_hash',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'manifest_json' => 'array',
            'released_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Module, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    /** @return HasMany<ModuleDependency, $this> */
    public function dependencies(): HasMany
    {
        return $this->hasMany(ModuleDependency::class);
    }

    /** @return HasMany<ModuleSchemaMigration, $this> */
    public function schemaMigrations(): HasMany
    {
        return $this->hasMany(ModuleSchemaMigration::class);
    }
}
