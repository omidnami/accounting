<?php

namespace App\Services\Accounting;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\Store;
use App\Services\Audit\AuditLogService;
use DomainException;
use Illuminate\Support\Facades\DB;

class AccountPackV2UpgradeService
{
    /**
     * Additive accounts introduced by BASE_IR@2.0.0.
     *
     * @var array<int, array{
     *     name: string,
     *     parent: string,
     *     type: AccountType,
     *     normal_balance: NormalBalance,
     *     requires_party?: bool
     * }>
     */
    private const ACCOUNTS = [
        '1108' => [
            'name' => 'پیش‌پرداخت تأمین‌کننده‌ها',
            'parent' => '1100',
            'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit,
            'requires_party' => true,
        ],
        '1109' => [
            'name' => 'کالای در راه بین شعب',
            'parent' => '1100',
            'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit,
        ],
        '2105' => [
            'name' => 'پیش‌دریافت‌های مشتریان',
            'parent' => '2100',
            'type' => AccountType::Liability,
            'normal_balance' => NormalBalance::Credit,
            'requires_party' => true,
        ],
        '3103' => [
            'name' => 'حساب متوازن‌کننده افتتاحیه',
            'parent' => '3100',
            'type' => AccountType::Equity,
            'normal_balance' => NormalBalance::Credit,
        ],
        '3201' => [
            'name' => 'برداشت سرمایه',
            'parent' => '3200',
            'type' => AccountType::Equity,
            'normal_balance' => NormalBalance::Debit,
        ],
        '4104' => [
            'name' => 'درآمد تعدیل موجودی',
            'parent' => '4100',
            'type' => AccountType::Revenue,
            'normal_balance' => NormalBalance::Credit,
        ],
        '4201' => [
            'name' => 'سایر درآمدها',
            'parent' => '4200',
            'type' => AccountType::Revenue,
            'normal_balance' => NormalBalance::Credit,
        ],
        '4202' => [
            'name' => 'درآمد بهره',
            'parent' => '4200',
            'type' => AccountType::Revenue,
            'normal_balance' => NormalBalance::Credit,
        ],
        '4203' => [
            'name' => 'سود تسعیر تسویه',
            'parent' => '4200',
            'type' => AccountType::Revenue,
            'normal_balance' => NormalBalance::Credit,
        ],
        '5107' => [
            'name' => 'کسری و اختلاف موجودی',
            'parent' => '5100',
            'type' => AccountType::Expense,
            'normal_balance' => NormalBalance::Debit,
        ],
        '5108' => [
            'name' => 'هزینه خدمات و کالای غیرانباری',
            'parent' => '5100',
            'type' => AccountType::Expense,
            'normal_balance' => NormalBalance::Debit,
        ],
        '5201' => [
            'name' => 'هزینه‌های بانکی و مالی',
            'parent' => '5200',
            'type' => AccountType::Expense,
            'normal_balance' => NormalBalance::Debit,
        ],
        '5202' => [
            'name' => 'اختلاف گرد کردن ارز',
            'parent' => '5200',
            'type' => AccountType::Expense,
            'normal_balance' => NormalBalance::Debit,
        ],
        '5203' => [
            'name' => 'زیان تسعیر تسویه',
            'parent' => '5200',
            'type' => AccountType::Expense,
            'normal_balance' => NormalBalance::Debit,
        ],
    ];

    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<int, string>
     */
    public function missingCodes(Store $store): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys(self::ACCOUNTS)),
            fn (string $code): bool => ! Account::query()
                ->where('store_id', $store->id)
                ->where('code', $code)
                ->exists(),
        ));
    }

    /**
     * @return array{created: array<int, string>, existing: array<int, string>}
     */
    public function upgrade(Store $store): array
    {
        return DB::transaction(function () use ($store): array {
            $created = [];
            $existing = [];

            foreach (self::ACCOUNTS as $code => $definition) {
                $code = (string) $code;

                if (Account::query()
                    ->where('store_id', $store->id)
                    ->where('code', $code)
                    ->exists()) {
                    $existing[] = $code;

                    continue;
                }

                $parent = Account::query()
                    ->where('store_id', $store->id)
                    ->where('code', $definition['parent'])
                    ->first();

                if ($parent === null) {
                    throw new DomainException(
                        "حساب والد {$definition['parent']} برای ارتقای بستهٔ حساب‌ها پیدا نشد.",
                    );
                }

                $account = Account::query()->create([
                    'store_id' => $store->id,
                    'parent_id' => $parent->id,
                    'code' => $code,
                    'name' => $definition['name'],
                    'type' => $definition['type'],
                    'level' => AccountLevel::Subsidiary,
                    'normal_balance' => $definition['normal_balance'],
                    'requires_party' => $definition['requires_party'] ?? false,
                    'is_active' => true,
                ]);

                $this->audit->record(
                    'created',
                    $account,
                    [],
                    ['code' => $account->code, 'pack' => 'BASE_IR@2.0.0'],
                    "ایجاد حساب {$account->code} در ارتقای بستهٔ حساب‌ها",
                );

                $created[] = $code;
            }

            return [
                'created' => $created,
                'existing' => $existing,
            ];
        });
    }
}
