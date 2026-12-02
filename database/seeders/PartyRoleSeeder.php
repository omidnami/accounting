<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\PartyRole;
use App\Models\PartyRoleEntityType;
use App\Models\Supplier;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PartyRoleSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach ([
                ['code' => 'customer', 'name' => 'مشتری'],
                ['code' => 'supplier', 'name' => 'تأمین‌کننده'],
            ] as $definition) {
                $role = PartyRole::query()->firstOrCreate(
                    ['store_id' => null, 'code' => $definition['code']],
                    [
                        'name' => $definition['name'],
                        'is_system' => true,
                        'is_active' => true,
                        'version' => 1,
                    ],
                );

                foreach (['individual', 'organization'] as $entityType) {
                    PartyRoleEntityType::query()->firstOrCreate([
                        'party_role_id' => $role->id,
                        'entity_type' => $entityType,
                    ]);
                }
            }

            foreach (Customer::query()->get() as $customer) {
                $party = $customer->party;

                if (! $party) {
                    continue;
                }

                $party->syncRole('customer', (bool) $customer->is_active);
            }

            foreach (Supplier::query()->get() as $supplier) {
                $party = $supplier->party;

                if (! $party) {
                    continue;
                }

                $party->syncRole('supplier', (bool) $supplier->is_active);
            }
        });
    }
}
