<?php

use App\Enums\PartyEntityType;
use App\Models\DocumentPartyRole;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\PartyRoleAssignment;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\AccountSeeder;
use Database\Seeders\PartyRoleSeeder;
use Illuminate\Database\UniqueConstraintViolationException;

function partyRoleContext(): array
{
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'ROLE-PARTY-1',
        'entity_type' => 'organization',
        'name' => 'شرکت نقش‌دار',
        'is_active' => true,
    ]);

    return compact('store', 'party');
}

it('seeds system party roles and entity types', function () {
    partyRoleContext();

    expect(PartyRole::query()->where('code', 'customer')->exists())->toBeTrue()
        ->and(PartyRole::query()->where('code', 'supplier')->exists())->toBeTrue()
        ->and(PartyRole::query()->where('code', 'customer')->firstOrFail()->entityTypes()->count())->toBe(2);
});

it('assigns and deactivates a role on a party', function () {
    ['party' => $party] = partyRoleContext();

    $assignment = $party->syncRole('customer', true);

    expect($party->fresh()->hasRole('customer'))->toBeTrue()
        ->and($assignment->is_active)->toBeTrue();

    $party->syncRole('customer', false);

    expect($party->fresh()->hasRole('customer'))->toBeFalse();
});

it('supports a custom role without code changes', function () {
    ['store' => $store, 'party' => $party] = partyRoleContext();
    $role = PartyRole::query()->create([
        'store_id' => $store->id,
        'code' => 'employee',
        'name' => 'کارمند',
        'is_system' => false,
        'is_active' => true,
        'version' => 1,
    ]);

    $assignment = $party->syncRole('employee', true);

    expect($party->fresh()->hasRole('employee'))->toBeTrue()
        ->and($assignment->party_role_id)->toBe($role->id);
});

it('stores a document party role snapshot', function () {
    ['store' => $store, 'party' => $party] = partyRoleContext();
    $assignment = $party->syncRole('customer', true);

    $documentRole = DocumentPartyRole::query()->create([
        'document_type' => 'invoice',
        'document_id' => 1,
        'store_id' => $store->id,
        'party_id' => $party->id,
        'party_role_id' => $assignment->party_role_id,
        'party_role_assignment_id' => $assignment->id,
        'is_primary' => true,
        'party_role_snapshot' => ['code' => 'customer', 'name' => 'مشتری'],
        'party_snapshot' => ['code' => $party->code, 'name' => $party->name],
        'assignment_valid_from' => $assignment->valid_from->toDateString(),
        'document_date' => '2026-04-01',
    ]);

    expect($documentRole->party_role_snapshot['code'])->toBe('customer')
        ->and($documentRole->party_snapshot['code'])->toBe('ROLE-PARTY-1');
});


it('ignores a role that belongs to another store', function () {
    ['store' => $store, 'party' => $party] = partyRoleContext();
    $otherStore = Store::query()->create([
        'code' => 'ROLE-OTHER',
        'name' => 'فروشگاه دیگر',
    ]);
    $otherRole = PartyRole::query()->create([
        'store_id' => $otherStore->id,
        'code' => 'customer',
        'name' => 'مشتری فروشگاه دیگر',
        'is_system' => false,
        'is_active' => true,
        'version' => 1,
    ]);

    $assignment = $party->syncRole('customer', true);

    expect($assignment->party_role_id)->not->toBe($otherRole->id)
        ->and($assignment->role->store_id)->toBeNull();
});

it('rejects a role that does not allow the party entity type', function () {
    ['party' => $party] = partyRoleContext();
    $role = PartyRole::query()->create([
        'store_id' => null,
        'code' => 'organization_only',
        'name' => 'فقط حقوقی',
        'is_system' => false,
        'is_active' => true,
        'version' => 1,
    ]);
    $role->entityTypes()->create(['entity_type' => 'individual']);

    expect(fn () => $party->syncRole('organization_only', true))
        ->toThrow(DomainException::class);
});

it('does not treat an expired assignment as active', function () {
    ['party' => $party] = partyRoleContext();
    $assignment = $party->syncRole('customer', true);
    $assignment->forceFill([
        'valid_from' => now()->subDays(5)->toDateString(),
        'valid_to' => now()->subDay()->toDateString(),
        'is_active' => true,
    ])->save();

    expect($party->fresh()->hasRole('customer'))->toBeFalse();
});

it('keeps only one active assignment per party and role', function () {
    ['party' => $party] = partyRoleContext();
    $first = $party->syncRole('customer', true);
    $roleId = $first->party_role_id;

    PartyRoleAssignment::query()->create([
        'party_id' => $party->id,
        'party_role_id' => $roleId,
        'store_id' => $party->store_id,
        'is_active' => true,
        'valid_from' => now()->subDay()->toDateString(),
        'version' => 1,
    ]);

    $party->syncRole('customer', true);

    expect(PartyRoleAssignment::query()
        ->where('party_id', $party->id)
        ->where('party_role_id', $roleId)
        ->where('is_active', true)
        ->count())->toBe(1);
});


it('accepts a custom role through the party form request', function () {
    ['store' => $store] = partyRoleContext();
    $role = PartyRole::query()->create([
        'store_id' => null,
        'code' => 'employee',
        'name' => 'کارمند',
        'is_system' => false,
        'is_active' => true,
        'version' => 1,
    ]);
    foreach (['individual', 'organization'] as $entityType) {
        $role->entityTypes()->create(['entity_type' => $entityType]);
    }
    $manager = User::factory()->create();
    $manager->forceFill(['role' => 'manager'])->save();

    $this->actingAs($manager)
        ->post(route('parties.store'), [
            'code' => 'CUSTOM-ROLE-PARTY',
            'entity_type' => 'organization',
            'name' => 'شرکت کارمند',
            'is_active' => true,
            'version' => 0,
            'roles' => ['employee'],
        ])
        ->assertRedirect(route('parties.index'))
        ->assertSessionHasNoErrors();

    $party = Party::query()->where('code', 'CUSTOM-ROLE-PARTY')->firstOrFail();

    expect($party->hasRole('employee'))->toBeTrue();
});


it('creates a new assignment when a role is reactivated later', function () {
    ['party' => $party] = partyRoleContext();
    $first = $party->syncRole('customer', true);
    $first->forceFill([
        'is_active' => false,
        'valid_from' => now()->subDays(10)->toDateString(),
        'valid_to' => now()->subDays(5)->toDateString(),
    ])->save();

    $second = $party->syncRole('customer', true);

    expect($second->id)->not->toBe($first->id)
        ->and($second->is_active)->toBeTrue()
        ->and($first->fresh()->is_active)->toBeFalse()
        ->and($first->fresh()->valid_to)->not->toBeNull();
});


it('prevents duplicate global role codes', function () {
    partyRoleContext();
    PartyRole::query()->create([
        'store_id' => null,
        'code' => 'duplicate-role',
        'name' => 'نقش تکراری',
        'is_system' => false,
        'is_active' => true,
        'version' => 1,
    ]);

    expect(fn () => PartyRole::query()->create([
        'store_id' => null,
        'code' => 'duplicate-role',
        'name' => 'نقش تکراری دوم',
        'is_system' => false,
        'is_active' => true,
        'version' => 1,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('prevents duplicate document party role rows', function () {
    ['store' => $store, 'party' => $party] = partyRoleContext();
    $assignment = $party->syncRole('customer', true);
    $data = [
        'document_type' => 'invoice',
        'document_id' => 10,
        'store_id' => $store->id,
        'party_id' => $party->id,
        'party_role_id' => $assignment->party_role_id,
        'party_role_assignment_id' => $assignment->id,
        'is_primary' => true,
        'document_date' => '2026-04-01',
    ];

    DocumentPartyRole::query()->create($data);

    expect(fn () => DocumentPartyRole::query()->create($data))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('does not alter assignments when the role seeder runs again', function () {
    ['party' => $party] = partyRoleContext();
    $assignment = $party->syncRole('customer', true);
    $assignment->forceFill(['is_active' => false, 'valid_to' => now()->toDateString()])->save();

    app(PartyRoleSeeder::class)->run();

    expect($assignment->fresh()->is_active)->toBeFalse();
});
