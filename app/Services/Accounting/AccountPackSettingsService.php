<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountPack;
use App\Models\Store;
use App\Models\StoreAccountPack;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use DomainException;

class AccountPackSettingsService
{
    /**
     * @var array<string, string>
     */
    private array $labels = [
        'cash' => 'صندوق',
        'bank' => 'بانک',
        'card' => 'کارت',
        'accounts_receivable' => 'حساب‌های دریافتنی',
        'accounts_payable' => 'حساب‌های پرداختنی',
        'checks_receivable' => 'چک‌های دریافتنی',
        'checks_payable' => 'چک‌های پرداختنی',
        'inventory' => 'موجودی کالا',
        'goods_in_transit' => 'کالای در راه بین شعب',
        'cogs' => 'بهای تمام‌شده کالای فروش‌رفته',
        'sales' => 'فروش کالا',
        'sales_returns' => 'برگشت از فروش',
        'sales_discounts' => 'تخفیفات فروش',
        'services_expense' => 'هزینه خدمات و کالای غیرانباری',
        'purchase_return_difference' => 'اختلاف قیمت برگشت خرید',
        'inventory_adjustment_gain' => 'درآمد تعدیل موجودی',
        'inventory_adjustment_loss' => 'کسری و اختلاف موجودی',
        'vat_receivable' => 'مالیات خرید قابل بازیافت',
        'vat_payable' => 'مالیات فروش پرداختنی',
        'customer_advances' => 'پیش‌دریافت مشتریان',
        'supplier_advances' => 'پیش‌پرداخت تأمین‌کنندگان',
        'capital' => 'سرمایه',
        'drawings' => 'برداشت سرمایه',
        'retained_earnings' => 'سود و زیان انباشته',
        'opening_balance_equity' => 'حساب متوازن‌کننده افتتاحیه',
        'prepaid_expenses' => 'پیش‌پرداخت‌های عمومی',
        'fixed_assets' => 'دارایی‌های ثابت',
        'accrued_expenses' => 'هزینه‌های تعهدی',
        'other_income' => 'سایر درآمدها',
        'interest_income' => 'درآمد بهره',
        'realized_fx_gain' => 'سود تسعیر تسویه',
        'realized_fx_loss' => 'زیان تسعیر تسویه',
        'currency_rounding_difference' => 'اختلاف گرد کردن ارز',
        'misc_expense' => 'سایر هزینه‌های عملیاتی',
        'rent_expense' => 'هزینه اجاره',
        'payroll_expense' => 'هزینه حقوق و دستمزد',
        'utilities_expense' => 'هزینه آب، برق و گاز',
        'bank_fees_expense' => 'هزینه‌های بانکی و مالی',
    ];

    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Store $store): array
    {
        $storePack = StoreAccountPack::query()
            ->with('pack')
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->latest('applied_at')
            ->first();

        $pack = $storePack?->pack
            ?? AccountPack::query()->where('code', 'BASE_IR')->latest('id')->first();

        $mappings = AccountMapping::query()
            ->with('account')
            ->where('store_id', $store->id)
            ->orderBy('mapping_key')
            ->get()
            ->map(fn (AccountMapping $mapping): array => [
                'mapping_key' => $mapping->mapping_key,
                'label' => $this->labels[$mapping->mapping_key] ?? $mapping->mapping_key,
                'account_id' => $mapping->account_id,
                'account_code' => $mapping->account?->code,
                'account_name' => $mapping->account?->name,
                'version' => $mapping->version,
            ])
            ->values()
            ->all();

        return [
            'pack' => $pack === null ? null : [
                'code' => $pack->code,
                'version' => $pack->version,
                'name' => $pack->name,
                'items_count' => $pack->items()->count(),
                'mappings_count' => count($mappings),
                'manifest_hash' => $pack->manifest_hash,
                'applied_at' => $storePack?->applied_at?->toIso8601String(),
            ],
            'mappings' => $mappings,
            'accounts' => Account::query()
                ->where('store_id', $store->id)
                ->where('level', \App\Enums\AccountLevel::Subsidiary)
                ->where('is_active', true)
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn (Account $account): array => [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                ])
                ->values()
                ->all(),
        ];
    }

    public function updateMapping(
        Store $store,
        string $mappingKey,
        int $accountId,
        User $user,
    ): AccountMapping {
        $mapping = AccountMapping::query()
            ->where('store_id', $store->id)
            ->where('mapping_key', $mappingKey)
            ->firstOrFail();

        $account = Account::query()
            ->where('store_id', $store->id)
            ->where('is_active', true)
            ->find($accountId);

        if (! $account) {
            throw new DomainException('حساب انتخاب‌شده معتبر و متعلق به این فروشگاه نیست.');
        }

        if (! $account->isSubsidiary()) {
            throw new DomainException('مقصد mapping باید یک حساب معین باشد.');
        }

        $old = [
            'account_id' => $mapping->account_id,
            'version' => $mapping->version,
        ];

        $mapping->forceFill([
            'account_id' => $account->id,
            'is_active' => true,
            'created_by' => $user->id,
            'version' => $mapping->version + 1,
        ])->save();

        $this->audit->record(
            'updated',
            $mapping,
            $old,
            [
                'account_id' => $mapping->account_id,
                'version' => $mapping->version,
            ],
            "تغییر mapping «{$mappingKey}» به حساب {$account->code}",
        );

        return $mapping->refresh()->load('account');
    }
}
