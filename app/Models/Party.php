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

    public function hasRole(string $code, ?string $date = null): bool
    {
        $date ??= now()->toDateString();

        return $this->roleAssignments()
            ->where('is_active', true)
            ->whereDate('valid_from', '<=', $date)
            ->where(function ($query) use ($date): void {
                $query->whereNull('valid_to')
                    ->orWhereDate('valid_to', '>=', $date);
            })
            ->whereHas('role', function ($query) use ($code): void {
                $query->where('code', $code)
                    ->where(function ($query): void {
                        $query->whereNull('store_id')
                            ->orWhere('store_id', $this->store_id);
                    });
            })
            ->exists();
    }

    public function syncRole(string $code, bool $isActive, ?int $assignedBy = null): PartyRoleAssignment
    {
        $role = PartyRole::query()
            ->where('code', $code)
            ->where('is_active', true)
            ->where(function ($query): void {
                $query->whereNull('store_id')
                    ->orWhere('store_id', $this->store_id);
            })
            ->orderByRaw('store_id IS NULL ASC')
            ->first();

        if (! $role) {
            $exists = PartyRole::query()
                ->where('code', $code)
                ->where(function ($query): void {
                    $query->whereNull('store_id')
                        ->orWhere('store_id', $this->store_id);
                })
                ->exists();

            if ($exists) {
                throw new \DomainException("نقش «{$code}» فعال نیست.");
            }

            $role = PartyRole::query()->create([
                'store_id' => null,
                'code' => $code,
                'name' => $code,
                'is_system' => false,
                'is_active' => true,
                'version' => 1,
            ]);

            foreach (['individual', 'organization'] as $entityType) {
                $role->entityTypes()->create(['entity_type' => $entityType]);
            }
        }

        $allowedEntityTypes = $role->entityTypes()->pluck('entity_type');

        if ($allowedEntityTypes->isNotEmpty()
            && ! $allowedEntityTypes->contains($this->entity_type->value)) {
            throw new \DomainException("نقش «{$role->code}» برای نوع شخص این طرف‌حساب مجاز نیست.");
        }

        $assignment = $this->roleAssignments()
            ->where('party_role_id', $role->id)
            ->orderByDesc('valid_from')
            ->first();

        if (! $isActive) {
            if ($assignment === null) {
                return $this->roleAssignments()->create([
                    'party_role_id' => $role->id,
                    'store_id' => $this->store_id,
                    'is_active' => false,
                    'valid_from' => now()->toDateString(),
                    'valid_to' => now()->toDateString(),
                    'assigned_by' => $assignedBy,
                    'version' => 1,
                ]);
            }

            $assignment->forceFill([
                'is_active' => false,
                'valid_to' => now()->toDateString(),
                'assigned_by' => $assignedBy ?? $assignment->assigned_by,
            ])->save();

            return $assignment;
        }

        $this->roleAssignments()
            ->where('party_role_id', $role->id)
            ->where('is_active', true)
            ->when($assignment !== null, fn ($query) => $query->whereKeyNot($assignment->id))
            ->update([
                'is_active' => false,
                'valid_to' => now()->toDateString(),
            ]);

        if ($assignment !== null
            && $assignment->is_active
            && $assignment->valid_to === null) {
            if ($assignedBy !== null) {
                $assignment->forceFill(['assigned_by' => $assignedBy])->save();
            }

            return $assignment;
        }

        $today = now()->toDateString();

        if ($assignment !== null && $assignment->valid_from?->toDateString() === $today) {
            $assignment->forceFill([
                'is_active' => true,
                'valid_to' => null,
                'assigned_by' => $assignedBy ?? $assignment->assigned_by,
            ])->save();

            return $assignment;
        }

        return $this->roleAssignments()->create([
            'party_role_id' => $role->id,
            'store_id' => $this->store_id,
            'is_active' => true,
            'valid_from' => $today,
            'assigned_by' => $assignedBy,
            'version' => 1,
        ]);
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
