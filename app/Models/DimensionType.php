<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DimensionType extends Model
{
    protected $fillable = [
        'store_id',
        'code',
        'name',
        'source_kind',
        'module_code',
        'is_system',
        'is_active',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<DimensionValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(DimensionValue::class);
    }
}
