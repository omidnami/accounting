<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentPartyRole extends Model
{
    protected $fillable = [
        'document_type',
        'document_id',
        'store_id',
        'party_id',
        'party_role_id',
        'party_role_assignment_id',
        'is_primary',
        'primary_party_id',
        'party_role_snapshot',
        'party_snapshot',
        'assignment_valid_from',
        'assignment_valid_to',
        'document_date',
        'captured_at',
        'captured_by',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'party_role_snapshot' => 'array',
            'party_snapshot' => 'array',
            'assignment_valid_from' => 'immutable_date',
            'assignment_valid_to' => 'immutable_date',
            'document_date' => 'immutable_date',
            'captured_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * @return BelongsTo<PartyRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(PartyRole::class, 'party_role_id');
    }
}
