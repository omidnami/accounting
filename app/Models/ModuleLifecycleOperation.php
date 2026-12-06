<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModuleLifecycleOperation extends Model
{
    protected $fillable = [
        'store_id',
        'module_id',
        'operation',
        'status',
        'idempotency_key',
        'request_hash',
        'from_status',
        'to_status',
        'from_version',
        'to_version',
        'actor_id',
        'error_code',
        'error_message',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<Module, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return HasMany<ModuleLifecycleEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ModuleLifecycleEvent::class, 'operation_id');
    }
}
