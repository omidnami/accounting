<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModuleDependency extends Model
{
    protected $fillable = [
        'module_version_id',
        'dependency_module_code',
        'version_constraint',
        'required',
    ];

    protected function casts(): array
    {
        return ['required' => 'boolean'];
    }

    /** @return BelongsTo<ModuleVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ModuleVersion::class, 'module_version_id');
    }
}
