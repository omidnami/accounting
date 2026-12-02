<?php

namespace App\Services\Accounting;

use App\Enums\AccountLevel;
use App\Models\Account;
use App\Models\AccountMapping;
use DomainException;
use InvalidArgumentException;

class SettingService
{
    public function defaultAccountCode(string $key, ?int $storeId = null): string
    {
        if ($storeId !== null) {
            $mappedCode = AccountMapping::query()
                ->join('accounts', 'accounts.id', '=', 'account_mappings.account_id')
                ->where('account_mappings.store_id', $storeId)
                ->where('account_mappings.mapping_key', $key)
                ->where('account_mappings.is_active', true)
                ->value('accounts.code');

            if (is_string($mappedCode) && $mappedCode !== '') {
                return $mappedCode;
            }
        }

        $code = config("accounting.default_accounts.{$key}");

        if (! is_string($code) || $code === '') {
            throw new InvalidArgumentException("نگاشت حساب پیش‌فرض [{$key}] تعریف نشده است.");
        }

        return $code;
    }

    public function defaultAccount(string $key, ?int $storeId = null): Account
    {
        if ($storeId !== null) {
            $mapped = AccountMapping::query()
                ->with('account')
                ->where('store_id', $storeId)
                ->where('mapping_key', $key)
                ->where('is_active', true)
                ->first();

            if ($mapped?->account !== null
                && $mapped->account->is_active
                && $mapped->account->isSubsidiary()
                && (int) $mapped->account->store_id === $storeId) {
                return $mapped->account;
            }
        }

        $query = Account::query()
            ->where('code', $this->defaultAccountCode($key, $storeId))
            ->where('is_active', true);

        if ($storeId !== null) {
            $query->where(function ($query) use ($storeId): void {
                $query->where('store_id', $storeId)
                    ->orWhereNull('store_id');
            })->orderByRaw('store_id IS NULL');
        }

        $account = $query->first();

        if (! $account) {
            throw new DomainException("حساب پیش‌فرض فعال برای کلید [{$key}] پیدا نشد.");
        }

        if (! $account->isSubsidiary()) {
            throw new DomainException("حساب پیش‌فرض [{$key}] باید از سطح معین باشد.");
        }

        return $account;
    }

    public function defaultAccountId(string $key, ?int $storeId = null): int
    {
        return $this->defaultAccount($key, $storeId)->getKey();
    }

    /**
     * @return array<string, string>
     */
    public function mappings(): array
    {
        return config('accounting.default_accounts', []);
    }
}
