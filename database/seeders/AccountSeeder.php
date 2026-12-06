<?php

namespace Database\Seeders;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\Store;
use App\Models\TreasuryAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AccountSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(StoreSeeder::class);

        $store = Store::query()->where('code', 'MAIN')->firstOrFail();

        $accounts = [
            [
                'code' => '1000',
                'name' => 'دارایی‌ها',
                'type' => AccountType::Asset,
                'level' => AccountLevel::General,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1101',
                'name' => 'صندوق',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1102',
                'name' => 'بانک',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1103',
                'name' => 'حساب‌های دریافتنی',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
                'requires_party' => true,
            ],
            [
                'code' => '1104',
                'name' => 'موجودی کالا',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1105',
                'name' => 'پیش‌پرداخت‌ها',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1106',
                'name' => 'مالیات بر ارزش افزوده قابل بازیافت',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1107',
                'name' => 'چک‌های دریافتنی',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1201',
                'name' => 'دارایی‌های ثابت',
                'parent_code' => '1000',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '2000',
                'name' => 'بدهی‌ها',
                'type' => AccountType::Liability,
                'level' => AccountLevel::General,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '2101',
                'name' => 'حساب‌های پرداختنی',
                'parent_code' => '2000',
                'type' => AccountType::Liability,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
                'requires_party' => true,
            ],
            [
                'code' => '2102',
                'name' => 'مالیات بر ارزش افزوده پرداختنی',
                'parent_code' => '2000',
                'type' => AccountType::Liability,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '2103',
                'name' => 'چک‌های پرداختنی',
                'parent_code' => '2000',
                'type' => AccountType::Liability,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '2104',
                'name' => 'هزینه‌های تعهدی',
                'parent_code' => '2000',
                'type' => AccountType::Liability,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '3000',
                'name' => 'سرمایه',
                'type' => AccountType::Equity,
                'level' => AccountLevel::General,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '3101',
                'name' => 'سرمایه مالک',
                'parent_code' => '3000',
                'type' => AccountType::Equity,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '3102',
                'name' => 'سود و زیان انباشته',
                'parent_code' => '3000',
                'type' => AccountType::Equity,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '4000',
                'name' => 'درآمدها',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::General,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '4101',
                'name' => 'فروش کالا',
                'parent_code' => '4000',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '4102',
                'name' => 'برگشت از فروش',
                'parent_code' => '4000',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '4103',
                'name' => 'تخفیفات فروش',
                'parent_code' => '4000',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '4104',
                'name' => 'درآمد تعدیل موجودی',
                'parent_code' => '4000',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '5000',
                'name' => 'هزینه‌ها',
                'type' => AccountType::Expense,
                'level' => AccountLevel::General,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5101',
                'name' => 'بهای تمام‌شده کالای فروش‌رفته',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5102',
                'name' => 'هزینه اجاره',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5103',
                'name' => 'هزینه حقوق و دستمزد',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5104',
                'name' => 'هزینه آب، برق و گاز',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5105',
                'name' => 'سایر هزینه‌های عملیاتی',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5106',
                'name' => 'اختلاف قیمت برگشت خرید',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5107',
                'name' => 'کسری و اختلاف موجودی',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5108',
                'name' => 'هزینه خدمات و کالای غیرانباری',
                'parent_code' => '5000',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '1108',
                'name' => 'پیش‌پرداخت تأمین‌کننده‌ها',
                'type' => AccountType::Asset,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
                'requires_party' => true,
            ],
            [
                'code' => '2105',
                'name' => 'پیش‌دریافت‌های مشتریان',
                'type' => AccountType::Liability,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
                'requires_party' => true,
            ],
            [
                'code' => '3103',
                'name' => 'حساب متوازن‌کننده افتتاحیه',
                'type' => AccountType::Equity,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '3201',
                'name' => 'برداشت سرمایه',
                'type' => AccountType::Equity,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '4201',
                'name' => 'سایر درآمدها',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '4202',
                'name' => 'درآمد بهره',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '4203',
                'name' => 'سود تسعیر تسویه',
                'type' => AccountType::Revenue,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Credit,
            ],
            [
                'code' => '5201',
                'name' => 'هزینه‌های بانکی و مالی',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5202',
                'name' => 'اختلاف گرد کردن ارز',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
            [
                'code' => '5203',
                'name' => 'زیان تسعیر تسویه',
                'type' => AccountType::Expense,
                'level' => AccountLevel::Subsidiary,
                'normal_balance' => NormalBalance::Debit,
            ],
        ];

        DB::transaction(function () use ($accounts, $store): void {
            foreach ($accounts as $account) {
                if ($account['level'] !== AccountLevel::General) {
                    continue;
                }

                Account::query()->firstOrCreate(
                    [
                        'store_id' => $store->id,
                        'code' => $account['code'],
                    ],
                    [
                        'parent_id' => null,
                        'name' => $account['name'],
                        'type' => $account['type'],
                        'level' => $account['level'],
                        'normal_balance' => $account['normal_balance'],
                        'requires_party' => false,
                        'is_active' => true,
                    ],
                );
            }
        });

        $this->ensureThreeLevelStructure($store);

        DB::transaction(function () use ($accounts, $store): void {
            /** @var array<int, string> $classByPrefix */
            $classByPrefix = [
                '11' => '1100', '12' => '1200', '21' => '2100', '22' => '2200',
                '31' => '3100', '32' => '3200', '41' => '4100', '42' => '4200',
                '51' => '5100', '52' => '5200',
            ];
            $classIds = Account::query()
                ->where('store_id', $store->id)
                ->where('level', AccountLevel::ClassLevel)
                ->pluck('id', 'code');

            foreach ($accounts as $account) {
                if ($account['level'] !== AccountLevel::Subsidiary) {
                    continue;
                }

                $classCode = $classByPrefix[(int) substr((string) $account['code'], 0, 2)] ?? null;
                $parentId = $classCode !== null ? ($classIds[$classCode] ?? null) : null;

                Account::query()->firstOrCreate(
                    [
                        'store_id' => $store->id,
                        'code' => $account['code'],
                    ],
                    [
                        'parent_id' => $parentId,
                        'name' => $account['name'],
                        'type' => $account['type'],
                        'level' => $account['level'],
                        'normal_balance' => $account['normal_balance'],
                        'requires_party' => $account['requires_party'] ?? false,
                        'is_active' => true,
                    ],
                );
            }
        });

        $branch = $store->defaultBranch;
        $cash = Account::query()->where('store_id', $store->id)->where('code', '1101')->firstOrFail();
        $bank = Account::query()->where('store_id', $store->id)->where('code', '1102')->firstOrFail();

        TreasuryAccount::query()->firstOrCreate(
            ['branch_id' => $branch->id, 'code' => 'CASH'],
            [
                'store_id' => $store->id,
                'gl_account_id' => $cash->id,
                'name' => 'صندوق اصلی',
                'type' => TreasuryAccountType::Cash,
                'is_default' => true,
                'is_active' => true,
            ],
        );
        TreasuryAccount::query()->firstOrCreate(
            ['branch_id' => $branch->id, 'code' => 'BANK'],
            [
                'store_id' => $store->id,
                'gl_account_id' => $bank->id,
                'name' => 'بانک اصلی',
                'type' => TreasuryAccountType::Bank,
                'is_default' => true,
                'is_active' => true,
            ],
        );
        TreasuryAccount::query()->firstOrCreate(
            ['branch_id' => $branch->id, 'code' => 'CARD'],
            [
                'store_id' => $store->id,
                'gl_account_id' => $bank->id,
                'name' => 'کارت اصلی',
                'type' => TreasuryAccountType::Card,
                'is_default' => true,
                'is_active' => true,
            ],
        );

        $this->call(AccountPackSeeder::class);
        $this->call(DimensionSeeder::class);
        $this->call(PartyRoleSeeder::class);
    }

    private function ensureThreeLevelStructure(Store $store): void
    {
        $classes = [
            '1100' => ['name' => 'دارایی جاری', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit],
            '1200' => ['name' => 'دارایی غیرجاری', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit],
            '2100' => ['name' => 'بدهی جاری', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit],
            '3100' => ['name' => 'سرمایه و سود انباشته', 'type' => AccountType::Equity, 'normal_balance' => NormalBalance::Credit],
            '3200' => ['name' => 'برداشت و contra equity', 'type' => AccountType::Equity, 'normal_balance' => NormalBalance::Debit],
            '4100' => ['name' => 'درآمد عملیاتی', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit],
            '4200' => ['name' => 'سایر درآمدها', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit],
            '5100' => ['name' => 'بهای تمام‌شده و هزینهٔ عملیاتی', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit],
            '5200' => ['name' => 'هزینه‌های مالی و بانکی', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit],
        ];

        /** @var array<int, string> $classByPrefix */
        $classByPrefix = [
            '11' => '1100', '12' => '1200', '21' => '2100', '22' => '2200',
            '31' => '3100', '32' => '3200', '41' => '4100', '42' => '4200',
            '51' => '5100', '52' => '5200',
        ];

        DB::transaction(function () use ($store, $classes, $classByPrefix): void {
            $groupIds = Account::query()
                ->where('store_id', $store->id)
                ->where('level', AccountLevel::General)
                ->pluck('id', 'code');

            foreach ($classes as $code => $class) {
                $groupId = $groupIds[substr((string) $code, 0, 1).'000'] ?? null;

                if ($groupId === null) {
                    continue;
                }

                Account::query()->firstOrCreate(
                    ['store_id' => $store->id, 'code' => $code],
                    [
                        'parent_id' => $groupId,
                        'name' => $class['name'],
                        'type' => $class['type'],
                        'level' => AccountLevel::ClassLevel,
                        'normal_balance' => $class['normal_balance'],
                        'requires_party' => false,
                        'is_active' => true,
                    ],
                );
            }

            $classIds = Account::query()
                ->where('store_id', $store->id)
                ->where('level', AccountLevel::ClassLevel)
                ->pluck('id', 'code');

            if (isset($classIds['1100'])) {
                Account::query()->firstOrCreate(
                    ['store_id' => $store->id, 'code' => '1109'],
                    [
                        'parent_id' => $classIds['1100'],
                        'name' => 'کالای در راه بین شعب',
                        'type' => AccountType::Asset,
                        'level' => AccountLevel::Subsidiary,
                        'normal_balance' => NormalBalance::Debit,
                        'requires_party' => false,
                        'is_active' => true,
                    ],
                );
            }

            $subsidiaries = Account::query()
                ->where('store_id', $store->id)
                ->where('level', AccountLevel::Subsidiary)
                ->get(['id', 'code']);

            foreach ($subsidiaries as $subsidiary) {
                $classCode = $classByPrefix[substr((string) $subsidiary->code, 0, 2)] ?? null;

                if ($classCode === null || ! isset($classIds[$classCode])) {
                    continue;
                }

                DB::table('accounts')
                    ->where('id', $subsidiary->id)
                    ->update(['parent_id' => $classIds[$classCode]]);
            }
        });

    }
}
