<?php

namespace App\Services\Parties;

use App\Models\DocumentPartyRole;
use App\Models\Party;
use App\Models\PartyRole;
use Illuminate\Database\Eloquent\Model;

class DocumentPartyRoleService
{
    public function capture(
        Model $document,
        Party $party,
        string $roleCode,
        string $documentDate,
        ?int $userId = null,
    ): ?DocumentPartyRole {
        $role = PartyRole::query()
            ->where('code', $roleCode)
            ->where('is_active', true)
            ->where(function ($query) use ($party): void {
                $query->whereNull('store_id')
                    ->orWhere('store_id', $party->store_id);
            })
            ->orderByRaw('store_id IS NULL ASC')
            ->first();

        if (! $role) {
            return null;
        }

        $assignment = $party->roleAssignments()
            ->where('party_role_id', $role->id)
            ->where('is_active', true)
            ->whereDate('valid_from', '<=', $documentDate)
            ->where(function ($query) use ($documentDate): void {
                $query->whereNull('valid_to')
                    ->orWhereDate('valid_to', '>=', $documentDate);
            })
            ->orderByDesc('valid_from')
            ->first();

        $documentRole = DocumentPartyRole::query()->firstOrNew([
            'document_type' => $document->getMorphClass(),
            'document_id' => $document->getKey(),
            'party_id' => $party->id,
            'party_role_id' => $role->id,
        ]);

        $documentRole->fill([
            'store_id' => $party->store_id,
            'party_role_assignment_id' => $assignment?->id,
            'is_primary' => true,
            'party_role_snapshot' => [
                'code' => $role->code,
                'name' => $role->name,
            ],
            'party_snapshot' => [
                'id' => $party->id,
                'code' => $party->code,
                'name' => $party->name,
                'entity_type' => $party->entity_type->value,
            ],
            'assignment_valid_from' => $assignment?->valid_from?->toDateString(),
            'assignment_valid_to' => $assignment?->valid_to?->toDateString(),
            'document_date' => $documentDate,
            'captured_at' => now(),
            'captured_by' => $userId,
        ])->save();

        return $documentRole;
    }
}
