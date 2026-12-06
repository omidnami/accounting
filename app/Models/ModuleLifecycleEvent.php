<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModuleLifecycleEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'operation_id',
        'store_id',
        'module_id',
        'event',
        'from_status',
        'to_status',
        'actor_id',
        'reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<ModuleLifecycleOperation, $this> */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(ModuleLifecycleOperation::class, 'operation_id');
    }
}
