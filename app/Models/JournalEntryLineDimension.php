<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalEntryLineDimension extends Model
{
    protected $fillable = [
        'journal_entry_line_id',
        'dimension_type_id',
        'dimension_value_id',
        'dimension_type_code_snapshot',
        'value_code_snapshot',
        'value_name_snapshot',
        'value_version_snapshot',
        'snapshot_source',
    ];

    protected function casts(): array
    {
        return [
            'value_version_snapshot' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<JournalEntryLine, $this>
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(JournalEntryLine::class, 'journal_entry_line_id');
    }

    /**
     * @return BelongsTo<DimensionType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DimensionType::class, 'dimension_type_id');
    }

    /**
     * @return BelongsTo<DimensionValue, $this>
     */
    public function value(): BelongsTo
    {
        return $this->belongsTo(DimensionValue::class, 'dimension_value_id');
    }
}
