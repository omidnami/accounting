<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\AccountDimensionRequirement;
use App\Models\Branch;
use App\Models\DimensionType;
use App\Models\Party;
use App\Models\Store;
use App\Models\TreasuryAccount;
use App\Models\Warehouse;
use App\Services\Accounting\DimensionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DimensionSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            'party' => ['name' => 'طرف‌حساب', 'source_kind' => 'party'],
            'branch' => ['name' => 'شعبه', 'source_kind' => 'branch'],
            'warehouse' => ['name' => 'انبار', 'source_kind' => 'warehouse'],
            'treasury_account' => ['name' => 'حساب خزانه', 'source_kind' => 'treasury_account'],
            'cost_center' => ['name' => 'مرکز هزینه', 'source_kind' => 'custom'],
            'profit_center' => ['name' => 'مرکز سود', 'source_kind' => 'custom'],
            'project' => ['name' => 'پروژه', 'source_kind' => 'custom'],
        ];

        DB::transaction(function () use ($types): void {
            foreach ($types as $code => $type) {
                DimensionType::query()->firstOrCreate(
                    ['store_id' => null, 'code' => $code],
                    [
                        'name' => $type['name'],
                        'source_kind' => $type['source_kind'],
                        'is_system' => true,
                        'is_active' => true,
                        'version' => 1,
                    ],
                );
            }
        });

        $stores = Store::query()->get();

        foreach ($stores as $store) {
            $this->seedStore($store);
        }
    }

    private function seedStore(Store $store): void
    {
        $dimensions = app(DimensionService::class);

        DB::transaction(function () use ($store, $dimensions): void {
            foreach (Party::query()->where('store_id', $store->id)->get() as $party) {
                $dimensions->partyValue($store, $party);
            }

            foreach (Branch::query()->where('store_id', $store->id)->get() as $branch) {
                $dimensions->branchValue($store, $branch);
            }

            foreach (Warehouse::query()->where('store_id', $store->id)->get() as $warehouse) {
                $dimensions->warehouseValue($store, $warehouse);
            }

            foreach (TreasuryAccount::query()->where('store_id', $store->id)->get() as $account) {
                $dimensions->treasuryValue($store, $account);
            }

            $partyType = DimensionType::query()
                ->where('store_id', null)
                ->where('code', 'party')
                ->firstOrFail();

            $accounts = Account::query()
                ->where('store_id', $store->id)
                ->where('requires_party', true)
                ->get();

            foreach ($accounts as $account) {
                AccountDimensionRequirement::query()->firstOrCreate(
                    [
                        'account_id' => $account->id,
                        'dimension_type_id' => $partyType->id,
                        'version' => 1,
                    ],
                    [
                        'store_id' => $store->id,
                        'required' => true,
                        'effective_from' => null,
                        'effective_to' => null,
                    ],
                );
            }
        });
    }
}
