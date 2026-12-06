<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $party_id
 * @property int $party_role_id
 * @property int $store_id
 * @property bool $is_active
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property int|null $assigned_by
 * @property int $version
 */
class PartyRoleAssignment extends Model
{
    protected $fillable = [
        'party_id',
        'party_role_id',
        'store_id',
        'is_active',
        'valid_from',
        'valid_to',
        'profile_json',
        'assigned_by',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'profile_json' => 'array',
            'version' => 'integer',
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

    /**
     * @return BelongsTo<User, $this>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
