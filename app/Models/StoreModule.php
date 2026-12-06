<?php

namespace App\Models;

use App\Enums\ModuleStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property ModuleStatus $status
 * @property bool $enabled
 * @property array<string, mixed>|null $settings_json
 * @property CarbonImmutable|null $installed_at
 * @property CarbonImmutable|null $enabled_at
 * @property CarbonImmutable|null $disabled_at
 */
class StoreModule extends Model
{
    protected $fillable = [
        'store_id',
        'module',
        'module_id',
        'enabled',
        'status',
        'installed_module_version_id',
        'target_module_version_id',
        'settings_json',
        'installed_manifest_hash',
        'installed_at',
        'enabled_at',
        'disabled_at',
        'lock_version',
        'updated_by',
        'last_error_code',
        'last_error_message',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'status' => ModuleStatus::class,
            'settings_json' => 'array',
            'installed_at' => 'immutable_datetime',
            'enabled_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'lock_version' => 'integer',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Module, $this> */
    public function moduleModel(): BelongsTo
    {
        return $this->belongsTo(Module::class, 'module_id');
    }

    /** @return BelongsTo<ModuleVersion, $this> */
    public function installedVersion(): BelongsTo
    {
        return $this->belongsTo(ModuleVersion::class, 'installed_module_version_id');
    }
}
