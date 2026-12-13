<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable|null $applied_at
 */
class ModuleSchemaMigration extends Model
{
    protected $fillable = [
        'module_version_id',
        'migration_name',
        'checksum',
        'batch',
        'status',
        'applied_at',
        'rolled_back_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'applied_at' => 'immutable_datetime',
            'rolled_back_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ModuleVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ModuleVersion::class, 'module_version_id');
    }
}
