<?php

namespace App\Services\Accounting;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\Store;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use DomainException;

class AccountPackUpgradeService
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function parity(Store $store, AccountPack $pack): array
    {
        $items = $pack->items()->orderBy('sort_order')->get();
        $accounts = Account::query()
            ->where('store_id', $store->id)
            ->get()
            ->keyBy('code');
        $mappings = AccountMapping::query()
            ->where('store_id', $store->id)
            ->get()
            ->keyBy('mapping_key');
        $issues = [];
        $missingAccounts = 0;

        foreach ($items as $item) {
            $account = $accounts->get($item->code);

            if (! $account) {
                $missingAccounts++;
                $issues[] = $this->issue(
                    'missing_account',
                    $item->code,
                    "حساب {$item->code} — {$item->name} در فروشگاه وجود ندارد.",
                );

                continue;
            }

            if ($account->type->value !== $item->type) {
                $issues[] = $this->issue(
                    'type_mismatch',
                    $item->code,
                    "ماهیت حساب {$item->code} با بسته یکسان نیست.",
                );
            }

            if ($account->level->value !== $item->level) {
                $issues[] = $this->issue(
                    'level_mismatch',
                    $item->code,
                    "سطح حساب {$item->code} با بسته یکسان نیست.",
                );
            }

            if ($item->parent_code !== null && $account->parent?->code !== $item->parent_code) {
                $issues[] = $this->issue(
                    'parent_mismatch',
                    $item->code,
                    "والد حساب {$item->code} باید {$item->parent_code} باشد.",
                );
            }
        }

        $missingMappings = 0;

        foreach ((array) config('accounting.default_accounts', []) as $mappingKey => $code) {
            if (! $accounts->has($code)) {
                continue;
            }

            if (! $mappings->has($mappingKey)) {
                $missingMappings++;
                $issues[] = $this->issue(
                    'missing_mapping',
                    $mappingKey,
                    "نگاشت «{$mappingKey}» وجود ندارد.",
                );
            }
        }

        $blocking = collect($issues)->whereIn('type', [
            'type_mismatch',
            'level_mismatch',
            'parent_mismatch',
        ])->count();

        return [
            'pack' => [
                'code' => $pack->code,
                'version' => $pack->version,
            ],
            'counts' => [
                'pack_items' => $items->count(),
                'store_accounts' => $accounts->count(),
                'mappings' => $mappings->count(),
                'missing_accounts' => $missingAccounts,
                'missing_mappings' => $missingMappings,
                'blocking_issues' => $blocking,
            ],
            'can_apply' => $blocking === 0 && ($missingAccounts > 0 || $missingMappings > 0),
            'issues' => $issues,
        ];
    }

    /**
     * @return array{created_accounts: int, created_mappings: int}
     */
    public function apply(Store $store, AccountPack $pack, User $user): array
    {
        $parity = $this->parity($store, $pack);

        if (($parity['counts']['blocking_issues'] ?? 0) > 0) {
            throw new DomainException('پیش از اعمال بسته، اختلاف ساختاری حساب‌ها را برطرف کنید.');
        }

        $items = $pack->items()
            ->orderByRaw("CASE level WHEN 'general' THEN 1 WHEN 'class' THEN 2 ELSE 3 END")
            ->orderBy('sort_order')
            ->get();
        $createdAccounts = 0;
        $createdMappings = 0;

        foreach ($items as $item) {
            if (Account::query()->where('store_id', $store->id)->where('code', $item->code)->exists()) {
                continue;
            }

            $parentId = null;

            if ($item->parent_code !== null) {
                $parentId = Account::query()
                    ->where('store_id', $store->id)
                    ->where('code', $item->parent_code)
                    ->value('id');
            }

            $account = Account::query()->create([
                'store_id' => $store->id,
                'parent_id' => $parentId,
                'code' => $item->code,
                'name' => $item->name,
                'type' => AccountType::from($item->type),
                'level' => AccountLevel::from($item->level),
                'normal_balance' => NormalBalance::from($item->normal_balance),
                'requires_party' => $item->requires_party,
                'is_active' => true,
            ]);

            $this->audit->record(
                'created',
                $account,
                [],
                ['code' => $account->code, 'pack' => $pack->label()],
                "ایجاد حساب {$account->code} از بستهٔ {$pack->label()}",
            );

            $createdAccounts++;
        }

        foreach ((array) config('accounting.default_accounts', []) as $mappingKey => $code) {
            if (AccountMapping::query()
                ->where('store_id', $store->id)
                ->where('mapping_key', $mappingKey)
                ->exists()) {
                continue;
            }

            $account = Account::query()
                ->where('store_id', $store->id)
                ->where('code', $code)
                ->where('is_active', true)
                ->first();

            if (! $account) {
                continue;
            }

            $mapping = AccountMapping::query()->create([
                'store_id' => $store->id,
                'account_pack_id' => $pack->id,
                'mapping_key' => $mappingKey,
                'account_id' => $account->id,
                'is_active' => true,
                'created_by' => $user->id,
                'version' => 1,
            ]);

            $this->audit->record(
                'created',
                $mapping,
                [],
                ['mapping_key' => $mappingKey, 'account_id' => $account->id],
                "ایجاد نگاشت {$mappingKey} از بستهٔ {$pack->label()}",
            );

            $createdMappings++;
        }

        return [
            'created_accounts' => $createdAccounts,
            'created_mappings' => $createdMappings,
        ];
    }

    /**
     * @return array{type: string, code: string, message: string}
     */
    private function issue(string $type, string $code, string $message): array
    {
        return compact('type', 'code', 'message');
    }
}
