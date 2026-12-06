<?php

namespace App\Services\Accounting;

use App\Enums\AccountLevel;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\AccountDimensionRequirement;
use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\Store;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use DomainException;
use Illuminate\Support\Str;

class DimensionSettingsService
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Store $store): array
    {
        $requirementTypes = DimensionType::query()
            ->whereIn('code', ['cost_center', 'profit_center'])
            ->where('is_active', true)
            ->get()
            ->keyBy('code');

        $requirementMap = AccountDimensionRequirement::query()
            ->where('store_id', $store->id)
            ->whereIn('dimension_type_id', $requirementTypes->pluck('id'))
            ->orderByDesc('version')
            ->get()
            ->groupBy(fn (AccountDimensionRequirement $requirement): string => $requirement->account_id.'-'.$requirement->dimension_type_id)
            ->map(fn ($group) => $group->first());

        $requirementAccounts = Account::query()
            ->where('store_id', $store->id)
            ->whereIn('type', [AccountType::Revenue, AccountType::Expense])
            ->where('level', AccountLevel::Subsidiary)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type'])
            ->map(function (Account $account) use ($requirementTypes, $requirementMap): array {
                $accountRequirements = [];

                foreach (['cost_center', 'profit_center'] as $code) {
                    $type = $requirementTypes->get($code);
                    $requirement = $type === null
                        ? null
                        : $requirementMap->get($account->id.'-'.$type->id);

                    $accountRequirements[$code] = $type !== null
                        && ($code !== 'cost_center' || $account->type === AccountType::Expense)
                        && $requirement !== null
                        && (bool) $requirement->required;
                }

                return [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type->value,
                    'requirements' => $accountRequirements,
                ];
            })
            ->values()
            ->all();

        return [
            'requirementAccounts' => $requirementAccounts,
            'types' => DimensionType::query()
                ->whereIn('code', ['project', 'cost_center', 'profit_center'])
                ->where('is_active', true)
                ->orderBy('code')
                ->get()
                ->map(fn (DimensionType $type): array => [
                    'id' => $type->id,
                    'code' => $type->code,
                    'name' => $type->name,
                    'values' => DimensionValue::query()
                        ->where('dimension_type_id', $type->id)
                        ->where('store_id', $store->id)
                        ->orderBy('code')
                        ->get()
                        ->map(fn (DimensionValue $value): array => [
                            'id' => $value->id,
                            'code' => $value->code,
                            'name' => $value->name,
                            'is_active' => $value->is_active,
                            'usage_count' => $value->journalEntryLineDimensions()->count(),
                        ])
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    public function create(
        Store $store,
        int $typeId,
        string $code,
        string $name,
        User $user,
    ): DimensionValue {
        $type = $this->customType($typeId);

        $code = Str::upper(trim($code));

        if ($code === '') {
            throw new DomainException('کد مقدار تفصیلی الزامی است.');
        }

        if (DimensionValue::query()
            ->where('dimension_type_id', $type->id)
            ->where('store_id', $store->id)
            ->where('branch_scope_id', 0)
            ->where('code', $code)
            ->exists()) {
            throw new DomainException('این کد برای نوع انتخاب‌شده قبلاً ثبت شده است.');
        }

        $value = DimensionValue::query()->create([
            'dimension_type_id' => $type->id,
            'store_id' => $store->id,
            'branch_id' => null,
            'branch_scope_id' => 0,
            'source_kind' => 'custom',
            'code' => $code,
            'name' => trim($name),
            'is_active' => true,
            'valid_from' => null,
            'valid_to' => null,
            'version' => 1,
        ]);

        $this->audit->record('created', $value, [], [
            'code' => $value->code,
            'name' => $value->name,
            'type' => $type->code,
        ], "ایجاد مقدار تفصیلی {$value->code}");

        return $value;
    }

    public function update(
        Store $store,
        DimensionValue $value,
        string $code,
        string $name,
        bool $isActive,
        User $user,
    ): DimensionValue {
        $this->assertValue($store, $value);
        $code = Str::upper(trim($code));

        if ($code === '') {
            throw new DomainException('کد مقدار تفصیلی الزامی است.');
        }

        $usage = $value->journalEntryLineDimensions()->count();

        if ($usage > 0 && $code !== $value->code) {
            throw new DomainException('کد مقدار تفصیلی پس از استفاده در سند قابل تغییر نیست.');
        }

        $duplicate = DimensionValue::query()
            ->where('dimension_type_id', $value->dimension_type_id)
            ->where('store_id', $store->id)
            ->where('branch_scope_id', 0)
            ->where('code', $code)
            ->whereKeyNot($value->id)
            ->exists();

        if ($duplicate) {
            throw new DomainException('این کد برای نوع انتخاب‌شده قبلاً ثبت شده است.');
        }

        $old = [
            'code' => $value->code,
            'name' => $value->name,
            'is_active' => $value->is_active,
        ];

        $value->forceFill([
            'code' => $usage > 0 ? $value->code : $code,
            'name' => trim($name),
            'is_active' => $isActive,
        ])->save();

        $this->audit->record('updated', $value, $old, [
            'code' => $value->code,
            'name' => $value->name,
            'is_active' => $value->is_active,
        ], "ویرایش مقدار تفصیلی {$value->code}");

        return $value;
    }

    public function delete(Store $store, DimensionValue $value, User $user): void
    {
        $this->assertValue($store, $value);

        if ($value->journalEntryLineDimensions()->exists()) {
            throw new DomainException('مقدار تفصیلی استفاده‌شده در سند قابل حذف نیست.');
        }

        if ($value->children()->exists()) {
            throw new DomainException('مقدار تفصیلی دارای زیرمجموعه قابل حذف نیست.');
        }

        $this->audit->record('deleted', $value, [
            'code' => $value->code,
            'name' => $value->name,
        ], [], "حذف مقدار تفصیلی {$value->code}");

        $value->delete();
    }

    /**
     * @param  array<int, array{cost_center?: bool, profit_center?: bool}>  $requirements
     */
    public function updateRequirements(Store $store, array $requirements, User $user): void
    {
        $types = DimensionType::query()
            ->whereIn('code', ['cost_center', 'profit_center'])
            ->where('is_active', true)
            ->get()
            ->keyBy('code');

        foreach ($requirements as $accountId => $values) {
            $account = Account::query()
                ->where('store_id', $store->id)
                ->where('is_active', true)
                ->find((int) $accountId);

            if (! $account || ! in_array($account->type, [AccountType::Revenue, AccountType::Expense], true)) {
                continue;
            }

            foreach (['cost_center', 'profit_center'] as $code) {
                $type = $types->get($code);

                if (! $type || ($code === 'cost_center' && $account->type !== AccountType::Expense)) {
                    continue;
                }

                $required = (bool) ($values[$code] ?? false);

                $latest = AccountDimensionRequirement::query()
                    ->where('account_id', $account->id)
                    ->where('dimension_type_id', $type->id)
                    ->orderByDesc('version')
                    ->first();

                if ($latest !== null && (bool) $latest->required === $required) {
                    continue;
                }

                $requirement = AccountDimensionRequirement::query()->create([
                    'account_id' => $account->id,
                    'store_id' => $store->id,
                    'dimension_type_id' => $type->id,
                    'required' => $required,
                    'version' => ($latest === null ? 0 : (int) $latest->version) + 1,
                    'effective_from' => now()->toDateString(),
                    'created_by' => $user->id,
                ]);

                $this->audit->record(
                    $latest === null ? 'created' : 'updated',
                    $requirement,
                    $latest === null ? [] : [
                        'required' => (bool) $latest->required,
                        'version' => $latest->version,
                    ],
                    [
                        'required' => $required,
                        'version' => $requirement->version,
                    ],
                    "تغییر الزام تفصیلی حساب {$account->code} برای {$type->code}",
                );
            }
        }
    }

    private function customType(int $typeId): DimensionType
    {
        $type = DimensionType::query()
            ->whereKey($typeId)
            ->where('is_active', true)
            ->first();

        if (! $type || ! in_array($type->code, ['project', 'cost_center', 'profit_center'], true)) {
            throw new DomainException('نوع تفصیلی انتخاب‌شده قابل مدیریت نیست.');
        }

        return $type;
    }

    private function assertValue(Store $store, DimensionValue $value): void
    {
        if ((int) $value->store_id !== (int) $store->id
            || $value->source_kind !== 'custom') {
            throw new DomainException('مقدار تفصیلی متعلق به این فروشگاه یا قابل ویرایش نیست.');
        }
    }
}
