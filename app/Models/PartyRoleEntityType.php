<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PartyRoleEntityType extends Model
{
    protected $table = 'party_role_entity_types';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'party_role_id',
        'entity_type',
    ];

    /**
     * @return BelongsTo<PartyRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(PartyRole::class, 'party_role_id');
    }
}
