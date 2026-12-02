<?php

namespace App\Services\Accounting;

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
        return [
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
