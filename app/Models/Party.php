<?php

namespace App\Models;

use App\Enums\PartyEntityType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property PartyEntityType $entity_type
 */
class Party extends Model
{
    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'store_id',
        'code',
        'entity_type',
        'name',
        'phone',
        'email',
        'national_id',
        'tax_id',
        'address',
        'is_active',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'entity_type' => PartyEntityType::class,
            'is_active' => 'boolean',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return HasOne<Customer, $this>
     */
    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class);
    }

    /**
     * @return HasOne<Supplier, $this>
     */
    public function supplier(): HasOne
    {
        return $this->hasOne(Supplier::class);
    }

    /**
     * @return HasMany<PartyRoleAssignment, $this>
     */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(PartyRoleAssignment::class);
    }

    /**
     * @return HasMany<DocumentPartyRole, $this>
     */
    public function documentRoles(): HasMany
    {
        return $this->hasMany(DocumentPartyRole::class);
    }

    public function hasRole(string $code): bool
    {
        return $this->roleAssignments()
            ->where('is_active', true)
            ->whereHas('role', fn ($query) => $query->where('code', $code))
            ->exists();
    }

    public function syncRole(string $code, bool $isActive, ?int $assignedBy = null): PartyRoleAssignment
    {
        $role = PartyRole::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->orderByRaw('store_id IS NULL DESC')
            ->first();

        if (! $role) {
            $role = PartyRole::query()->firstOrCreate(
                ['store_id' => null, 'code' => $code],
                [
                    'name' => $code,
                    'is_system' => false,
                    'is_active' => true,
                    'version' => 1,
                ],
            );
        }

        $assignment = $this->roleAssignments()
            ->where('party_role_id', $role->id)
            ->orderByDesc('valid_from')
            ->first();

        if ($assignment === null) {
            return $this->roleAssignments()->create([
                'party_role_id' => $role->id,
                'store_id' => $this->store_id,
                'is_active' => $isActive,
                'valid_from' => now()->toDateString(),
                'assigned_by' => $assignedBy,
                'version' => 1,
            ]);
        }

        $assignment->forceFill([
            'is_active' => $isActive,
            'valid_to' => $isActive ? null : now()->toDateString(),
            'assigned_by' => $assignedBy ?? $assignment->assigned_by,
        ])->save();

        return $assignment;
    }

    /**
     * @return HasMany<JournalEntryLine, $this>
     */
    public function journalEntryLines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    protected static function booted(): void
    {
        static::updating(function (Party $party): void {
            if (array_intersect(
                ['store_id', 'code', 'entity_type'],
                array_keys($party->getDirty()),
            ) !== []) {
                throw new \DomainException('کد، نوع و فروشگاه طرف‌حساب پس از ایجاد قابل تغییر نیست.');
            }
        });
    }
}
