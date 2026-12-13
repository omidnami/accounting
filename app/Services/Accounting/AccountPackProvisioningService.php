<?php

namespace App\Services\Accounting;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\Store;
use App\Models\StoreAccountPack;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountPackProvisioningService
{
    public function __construct(private readonly AuditLogService $audit) {}

    /**
     * @return array<string, mixed>
     */
    public function canonical(): array
    {
        return (array) config('account_pack', []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function manifest(): array
    {
        return array_values((array) data_get($this->canonical(), 'manifest', []));
    }

    public function pack(): AccountPack
    {
        $canonical = $this->canonical();
        $manifest = $this->manifest();
        $pack = AccountPack::query()->updateOrCreate(
            [
                'code' => (string) ($canonical['code'] ?? 'BASE_IR'),
                'version' => (string) ($canonical['version'] ?? '2.0.0'),
            ],
            [
                'name' => (string) ($canonical['name'] ?? 'بستهٔ پایهٔ حسابداری ایران'),
                'is_system' => true,
                'is_active' => true,
                'manifest_hash' => hash('sha256', (string) json_encode($manifest, JSON_UNESCAPED_UNICODE)),
            ],
        );

        foreach ($manifest as $item) {
            if (! isset($item['item_key'], $item['code'])) {
                continue;
            }

            $pack->items()->firstOrCreate(
                ['item_key' => (string) $item['item_key']],
                $item,
            );
        }

        return $pack->refresh();
    }

    /**
     * @return array{store_id: int, accounts_created: int, mappings_created: int, pack: string}
     */
    public function provision(Store $store, ?User $actor = null): array
    {
        return DB::transaction(function () use ($store, $actor): array {
            $pack = $this->pack();
            $accounts = $this->ensureAccounts($store);
            $accountsCreated = $accounts->where('wasRecentlyCreated', true)->count();
            $storePack = StoreAccountPack::query()->updateOrCreate(
                [
                    'store_id' => $store->id,
                    'account_pack_id' => $pack->id,
                ],
                [
                    'applied_at' => now(),
                    'applied_by' => $actor?->id,
                    'is_active' => true,
                ],
            );
            StoreAccountPack::query()
                ->where('store_id', $store->id)
                ->whereKeyNot($storePack->id)
                ->update(['is_active' => false]);
            $mappingsCreated = $this->ensureMappings($store, $pack, $accounts);
            $this->audit->record(
                'account_pack_provisioned',
                $store,
                [],
                [
                    'pack' => $pack->label(),
                    'manifest_hash' => $pack->manifest_hash,
                    'accounts_created' => $accountsCreated,
                    'mappings_created' => $mappingsCreated,
                ],
                "اعمال بستهٔ {$pack->label()} روی فروشگاه {$store->name}",
            );

            return [
                'store_id' => (int) $store->id,
                'accounts_created' => $accountsCreated,
                'mappings_created' => $mappingsCreated,
                'pack' => $pack->label(),
            ];
        }, attempts: 3);
    }

    /**
     * @return array<int, array{store_id: int, accounts_created: int, mappings_created: int, pack: string}>
     */
    public function provisionAll(?User $actor = null): array
    {
        return Store::query()
            ->orderBy('id')
            ->get()
            ->map(fn (Store $store): array => $this->provision($store, $actor))
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, Account>
     */
    private function ensureAccounts(Store $store): Collection
    {
        $items = collect($this->manifest())
            ->sortBy(fn (array $item): int => match ($item['level'] ?? '') {
                'general' => 0,
                'class' => 1,
                default => 2,
            } * 100000 + (int) ($item['sort_order'] ?? 0));
        $accounts = Account::query()
            ->where('store_id', $store->id)
            ->get()
            ->keyBy('code');

        foreach ($items as $item) {
            $code = (string) $item['code'];

            if ($accounts->has($code)) {
                continue;
            }

            $parentId = null;

            if (($item['parent_code'] ?? null) !== null) {
                $parentId = $accounts->get((string) $item['parent_code'])?->id;
            }

            $account = Account::query()->create([
                'store_id' => $store->id,
                'parent_id' => $parentId,
                'code' => $code,
                'name' => (string) $item['name'],
                'type' => AccountType::from((string) $item['type']),
                'level' => AccountLevel::from((string) $item['level']),
                'normal_balance' => NormalBalance::from((string) $item['normal_balance']),
                'requires_party' => (bool) ($item['requires_party'] ?? false),
                'is_active' => true,
            ]);
            $accounts->put($code, $account);
        }

        return $accounts->values();
    }

    /**
     * @param  Collection<int, Account>  $accounts
     */
    private function ensureMappings(Store $store, AccountPack $pack, Collection $accounts): int
    {
        $byCode = $accounts->keyBy('code');
        $created = 0;

        foreach ((array) config('accounting.default_accounts', []) as $mappingKey => $code) {
            $account = $byCode->get((string) $code);

            if ($account === null) {
                continue;
            }

            $mapping = AccountMapping::query()->firstOrCreate(
                ['store_id' => $store->id, 'mapping_key' => $mappingKey],
                [
                    'account_pack_id' => $pack->id,
                    'account_id' => $account->id,
                    'is_active' => true,
                    'version' => 1,
                ],
            );

            if ($mapping->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }
}
