<?php

namespace Database\Seeders;

use App\Enums\AccountLevel;
use App\Models\AccountPack;
use App\Models\Store;
use App\Services\Accounting\AccountPackProvisioningService;
use Illuminate\Database\Seeder;

class AccountPackSeeder extends Seeder
{
    public const PACK_CODE = 'BASE_IR';

    public const PACK_VERSION = '2.0.0';

    public function run(): void
    {
        $provisioning = app(AccountPackProvisioningService::class);
        $provisioning->pack();
        $this->seedLegacyPack();

        Store::query()
            ->orderBy('id')
            ->get()
            ->each(fn (Store $store) => $provisioning->provision($store));
    }

    private function seedLegacyPack(): void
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

        $items = collect((array) data_get(config('account_pack'), 'manifest', []))
            ->filter(fn (array $item): bool => ($item['code'] ?? null) !== '1109'
                && ($item['level'] ?? null) !== AccountLevel::ClassLevel->value)
            ->sortBy('code')
            ->map(function (array $item): array {
                $level = (string) ($item['level'] ?? AccountLevel::Subsidiary->value);

                return [
                    'item_key' => (string) $item['item_key'],
                    'code' => (string) $item['code'],
                    'name' => (string) $item['name'],
                    'type' => (string) $item['type'],
                    'level' => $level,
                    'parent_code' => $level === AccountLevel::Subsidiary->value
                        ? substr((string) $item['code'], 0, 1).'000'
                        : null,
                    'normal_balance' => (string) $item['normal_balance'],
                    'requires_party' => (bool) ($item['requires_party'] ?? false),
                    'is_contra' => (bool) ($item['is_contra'] ?? false),
                    'posting_policy' => (string) ($item['posting_policy'] ?? 'postable'),
                    'is_optional' => (bool) ($item['is_optional'] ?? false),
                    'sort_order' => (int) ($item['sort_order'] ?? $item['code']),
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
