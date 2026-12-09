<?php

namespace App\Services\Settings;

use App\Models\Store;
use App\Services\Audit\AuditLogService;
use DateTimeZone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class StoreSettingsService
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(Store $store): array
    {
        $store->loadMissing('baseCurrency');
        $branch = $store->defaultBranch()
            ->with(['warehouses' => fn ($query) => $query
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('name')])
            ->first();
        $defaultWarehouse = $branch?->warehouses
            ->firstWhere('is_default', true)
            ?? $branch?->warehouses->first();

        return [
            'store' => [
                'id' => $store->id,
                'code' => $store->code,
                'name' => $store->name,
                'legal_name' => $store->legal_name,
                'phone' => $store->phone,
                'email' => $store->email,
                'national_id' => $store->national_id,
                'tax_id' => $store->tax_id,
                'address' => $store->address,
                'timezone' => $store->timezone,
                'logo_url' => $store->logoUrl(),
                'base_currency' => [
                    'id' => $store->baseCurrency->id,
                    'code' => $store->baseCurrency->code,
                    'name' => $store->baseCurrency->name,
                ],
            ],
            'defaults' => [
                'branch' => $branch?->name,
                'warehouse' => $defaultWarehouse?->name,
            ],
            'timezones' => DateTimeZone::listIdentifiers(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Store $store, array $data): Store
    {
        $logo = $data['logo'] ?? null;
        $removeLogo = (bool) ($data['remove_logo'] ?? false);
        unset($data['logo'], $data['remove_logo']);

        $oldLogo = $store->logo_path;
        $newLogo = null;

        if ($logo instanceof UploadedFile) {
            $newLogo = $logo->store('store-logos', 'local');

            if ($newLogo === false) {
                throw new RuntimeException('ذخیره لوگوی مجموعه انجام نشد.');
            }
        } elseif ($removeLogo) {
            $newLogo = null;
        }

        $oldValues = $this->auditValues($store);
        $payload = [
            'name' => trim((string) $data['name']),
            'legal_name' => $this->nullableString($data['legal_name'] ?? null),
            'phone' => $this->nullableString($data['phone'] ?? null),
            'email' => $this->nullableString($data['email'] ?? null),
            'national_id' => $this->nullableString($data['national_id'] ?? null),
            'tax_id' => $this->nullableString($data['tax_id'] ?? null),
            'address' => $this->nullableString($data['address'] ?? null),
            'timezone' => (string) $data['timezone'],
        ];

        if ($logo instanceof UploadedFile || $removeLogo) {
            $payload['logo_path'] = $newLogo;
        }

        try {
            DB::transaction(function () use ($store, $payload, $oldValues): void {
                $store->update($payload);
                $this->audit->record(
                    'store_settings_updated',
                    $store,
                    $oldValues,
                    $this->auditValues($store),
                    'به‌روزرسانی اطلاعات و تنظیمات مجموعه',
                );
            }, attempts: 3);
        } catch (Throwable $exception) {
            if ($newLogo !== null) {
                Storage::disk('local')->delete($newLogo);
            }

            throw $exception;
        }

        if ($oldLogo !== null && $oldLogo !== $store->refresh()->logo_path) {
            Storage::disk('local')->delete($oldLogo);
        }

        return $store->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditValues(Store $store): array
    {
        return [
            'name' => $store->name,
            'legal_name' => $store->legal_name,
            'phone' => $store->phone,
            'email' => $store->email,
            'national_id' => $store->national_id,
            'tax_id' => $store->tax_id,
            'address' => $store->address,
            'timezone' => $store->timezone,
            'logo_path' => $store->logo_path,
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
