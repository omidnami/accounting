<?php

use App\Models\DocumentPartyRole;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Store;
use Database\Seeders\AccountSeeder;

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
