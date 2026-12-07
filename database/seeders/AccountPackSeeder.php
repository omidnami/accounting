<?php

namespace Database\Seeders;

use App\Enums\AccountLevel;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\Store;
use App\Models\StoreAccountPack;
use App\Services\Accounting\AccountPackV2UpgradeService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountPackSeeder extends Seeder
{
    public const PACK_CODE = 'BASE_IR';

    public const PACK_VERSION = '2.0.0';

    public function run(): void
    {
        $store = Store::query()->where('code', 'MAIN')->firstOrFail();

        DB::transaction(function () use ($store): void {
            app(AccountPackV2UpgradeService::class)->upgrade($store);

            $accounts = Account::query()
                ->where('store_id', $store->id)
                ->orderBy('code')
                ->get()
                ->keyBy('id');

            $pack = AccountPack::query()->firstOrCreate(
                ['code' => self::PACK_CODE, 'version' => self::PACK_VERSION],
                [
                    'name' => 'بستهٔ پایهٔ حسابداری ایران',
                    'is_system' => true,
                    'is_active' => true,
                ],
            );

            $parentCodes = $accounts->mapWithKeys(fn (Account $account): array => [
                $account->id => $accounts->get($account->parent_id)?->code,
            ]);

            $items = $accounts->map(function (Account $account) use ($parentCodes): array {
                return [
                    'item_key' => $account->code,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type->value,
                    'level' => $account->level->value,
                    'parent_code' => $parentCodes[$account->id] ?? null,
                    'normal_balance' => $account->normal_balance->value,
                    'requires_party' => $account->requires_party,
                    'is_contra' => in_array($account->code, (array) config('accounting.contra_account_codes', []), true),
                    'posting_policy' => $account->code === '3103' ? 'opening_only' : 'postable',
                    'is_optional' => false,
                    'sort_order' => (int) $account->code,
                ];
            })->values()->all();

            foreach ($items as $item) {
                $pack->items()->firstOrCreate(
                    ['item_key' => $item['item_key']],
                    $item,
                );
            }

            $manifestHash = hash('sha256', json_encode($items, JSON_UNESCAPED_UNICODE) ?: '');

            if ($pack->manifest_hash !== $manifestHash) {
                $pack->forceFill(['manifest_hash' => $manifestHash])->save();
            }

            StoreAccountPack::query()->firstOrCreate(
                ['store_id' => $store->id, 'account_pack_id' => $pack->id],
                [
                    'applied_at' => now(),
                    'is_active' => true,
                ],
            );

            $this->seedLegacyPack($accounts);

            $accountsByCode = $accounts->keyBy('code');

            foreach ((array) config('accounting.default_accounts', []) as $mappingKey => $code) {
                $account = $accountsByCode->get($code);

                if (! $account) {
                    continue;
                }

                AccountMapping::query()->firstOrCreate(
                    ['store_id' => $store->id, 'mapping_key' => $mappingKey],
                    [
                        'account_pack_id' => $pack->id,
                        'account_id' => $account->id,
                        'is_active' => true,
                        'version' => 1,
                    ],
                );
            }
        });
    }

    /**
     * @param  Collection<int, Account>  $accounts
     */
    private function seedLegacyPack($accounts): void
    {
        $pack = AccountPack::query()->firstOrCreate(
            ['code' => self::PACK_CODE, 'version' => '1.0.0'],
            [
                'name' => 'بستهٔ پایهٔ حسابداری ایران — نسخهٔ اول',
                'is_system' => true,
                'is_active' => false,
            ],
        );

        if (! $pack->wasRecentlyCreated) {
            return;
        }

        $items = $accounts
            ->filter(fn (Account $account): bool => $account->code !== '1109'
                && $account->level !== AccountLevel::ClassLevel)
            ->sortBy('code')
            ->map(function (Account $account): array {
                return [
                    'item_key' => $account->code,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type->value,
                    'level' => $account->level->value,
                    'parent_code' => $account->level === AccountLevel::Subsidiary
                        ? substr((string) $account->code, 0, 1).'000'
                        : null,
                    'normal_balance' => $account->normal_balance->value,
                    'requires_party' => $account->requires_party,
                    'is_contra' => in_array($account->code, (array) config('accounting.contra_account_codes', []), true),
                    'posting_policy' => $account->code === '3103' ? 'opening_only' : 'postable',
                    'is_optional' => false,
                    'sort_order' => (int) $account->code,
                ];
            })
            ->values();

        foreach ($items as $item) {
            $pack->items()->firstOrCreate(
                ['item_key' => $item['item_key']],
                $item,
            );
        }

        $pack->forceFill([
            'manifest_hash' => hash('sha256', json_encode($items->all(), JSON_UNESCAPED_UNICODE) ?: ''),
        ])->save();
    }
}
