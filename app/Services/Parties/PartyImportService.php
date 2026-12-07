<?php

namespace App\Services\Parties;

use App\Enums\PartyEntityType;
use App\Models\Customer;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Digits;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class PartyImportService
{
    /**
     * @return array{rows: array<int, array<string, mixed>>, summary: array{total: int, valid: int, invalid: int}}
     */
    public function preview(UploadedFile $file, Store $store): array
    {
        return $this->analyze($file, $store);
    }

    public function import(UploadedFile $file, Store $store, User $actor): int
    {
        $analysis = $this->analyze($file, $store);

        if ($analysis['summary']['invalid'] > 0) {
            throw new DomainException(
                "فایل دارای {$analysis['summary']['invalid']} ردیف خطا است؛ ابتدا پیش‌نمایش را اصلاح کنید.",
            );
        }

        try {
            return DB::transaction(function () use ($analysis, $store, $actor): int {
                foreach ($analysis['rows'] as $row) {
                    $party = Party::query()->create([
                        'store_id' => $store->id,
                        'code' => $row['code'],
                        'entity_type' => $row['entity_type'],
                        'name' => $row['name'],
                        'phone' => $row['phone'],
                        'email' => $row['email'],
                        'national_id' => $row['national_id'],
                        'tax_id' => $row['tax_id'],
                        'address' => $row['address'],
                        'is_active' => $row['is_active'],
                        'version' => 1,
                    ]);

                    if (in_array('customer', $row['roles'], true)) {
                        Customer::query()->create([
                            'party_id' => $party->id,
                            'is_active' => $row['is_active'],
                        ]);
                    }

                    if (in_array('supplier', $row['roles'], true)) {
                        Supplier::query()->create([
                            'party_id' => $party->id,
                            'is_active' => $row['is_active'],
                        ]);
                    }

                    foreach ($row['roles'] as $roleCode) {
                        $party->syncRole($roleCode, (bool) $row['is_active'], $actor->id);
                    }
                }

                return count($analysis['rows']);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('در فایل، کد طرف‌حساب تکراری یا متعلق به سند موجود است.');
        }
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, summary: array{total: int, valid: int, invalid: int}}
     */
    private function analyze(UploadedFile $file, Store $store): array
    {
        $rows = $this->readRows($file);
        $codes = array_values(array_filter(array_map(
            fn (array $row): string => $row['code'],
            $rows,
        )));
        $codeCounts = array_count_values($codes);
        $existingCodes = Party::query()
            ->where('store_id', $store->id)
            ->whereIn('code', $codes)
            ->pluck('code')
            ->flip();
        $roles = PartyRole::query()
            ->with('entityTypes:id,party_role_id,entity_type')
            ->where('is_active', true)
            ->where(function ($query) use ($store): void {
                $query->whereNull('store_id')->orWhere('store_id', $store->id);
            })
            ->get()
            ->keyBy('code');

        foreach ($rows as &$row) {
            $errors = [];
            $entityType = $this->entityType($row['entity_type_raw']);

            if ($row['code'] === '') {
                $errors[] = 'کد طرف‌حساب الزامی است.';
            } else {
                if (mb_strlen($row['code']) > 30) {
                    $errors[] = 'کد طرف‌حساب حداکثر ۳۰ نویسه است.';
                }

                if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/u', $row['code']) !== 1) {
                    $errors[] = 'کد طرف‌حساب فقط می‌تواند شامل حروف، اعداد، خط تیره و زیرخط باشد.';
                }

                if (($codeCounts[$row['code']] ?? 0) > 1) {
                    $errors[] = 'این کد در فایل تکراری است.';
                }

                if ($existingCodes->has($row['code'])) {
                    $errors[] = 'این کد قبلاً در فروشگاه ثبت شده است.';
                }
            }

            if ($row['name'] === '') {
                $errors[] = 'نام طرف‌حساب الزامی است.';
            } elseif (mb_strlen($row['name']) > 180) {
                $errors[] = 'نام طرف‌حساب حداکثر ۱۸۰ نویسه است.';
            }

            if ($entityType === null) {
                $errors[] = 'نوع شخص باید individual یا organization باشد.';
            }

            $roleCodes = $this->roles($row['roles_raw']);

            if ($roleCodes === []) {
                $errors[] = 'حداقل یک نقش برای طرف‌حساب انتخاب کنید.';
            }

            foreach ($roleCodes as $roleCode) {
                $role = $roles->get($roleCode);

                if ($role === null) {
                    $errors[] = "نقش «{$roleCode}» وجود ندارد یا فعال نیست.";

                    continue;
                }

                if ($entityType !== null
                    && $role->entityTypes->isNotEmpty()
                    && ! $role->entityTypes->contains(
                        fn ($entity): bool => $entity->entity_type === $entityType->value,
                    )) {
                    $errors[] = "نقش «{$roleCode}» برای این نوع شخص مجاز نیست.";
                }
            }

            if ($row['email'] !== null
                && filter_var($row['email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = 'ایمیل معتبر نیست.';
            }

            if ($row['phone'] !== null && mb_strlen($row['phone']) > 30) {
                $errors[] = 'تلفن حداکثر ۳۰ نویسه است.';
            }

            if ($row['national_id'] !== null && mb_strlen($row['national_id']) > 20) {
                $errors[] = 'کد ملی حداکثر ۲۰ نویسه است.';
            }

            if ($row['tax_id'] !== null && mb_strlen($row['tax_id']) > 30) {
                $errors[] = 'کد اقتصادی حداکثر ۳۰ نویسه است.';
            }

            if ($row['address'] !== null && mb_strlen($row['address']) > 2000) {
                $errors[] = 'آدرس حداکثر ۲۰۰۰ نویسه است.';
            }

            $isActive = $this->isActive($row['is_active_raw']);

            if ($isActive === null) {
                $errors[] = 'وضعیت فعال باید true/false یا فعال/غیرفعال باشد.';
            }

            $row['entity_type'] = $entityType instanceof PartyEntityType
                ? $entityType->value
                : PartyEntityType::Individual->value;
            $row['roles'] = $roleCodes;
            $row['is_active'] = $isActive ?? true;
            $row['errors'] = $errors;
            $row['valid'] = $errors === [];
        }

        unset($row);

        $invalid = count(array_filter(
            $rows,
            fn (array $row): bool => ! $row['valid'],
        ));

        return [
            'rows' => $rows,
            'summary' => [
                'total' => count($rows),
                'valid' => count($rows) - $invalid,
                'invalid' => $invalid,
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readRows(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw new DomainException('فایل ورود گروهی قابل خواندن نیست.');
        }

        try {
            $firstLine = fgets($handle);

            if ($firstLine === false) {
                throw new DomainException('فایل ورود گروهی خالی است.');
            }

            $delimiter = $this->delimiter($firstLine);
            rewind($handle);
            $columns = $this->columnMap($this->headers(fgets($handle) ?: '', $delimiter));
            $rows = [];
            $lineNumber = 1;

            while (($values = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $lineNumber++;

                if ($values === [null] || trim(implode('', $values)) === '') {
                    continue;
                }

                if (count($rows) >= 1000) {
                    throw new DomainException('حداکثر ۱۰۰۰ طرف‌حساب در هر فایل قابل ورود است.');
                }

                $row = [
                    'row_number' => $lineNumber,
                    'code' => $this->text($values, $columns['code']),
                    'name' => $this->text($values, $columns['name']),
                    'entity_type_raw' => $this->text($values, $columns['entity_type']),
                    'roles_raw' => $this->text($values, $columns['roles']),
                    'phone' => $this->nullableText($values, $columns['phone']),
                    'email' => $this->nullableText($values, $columns['email']),
                    'national_id' => $this->nullableText($values, $columns['national_id']),
                    'tax_id' => $this->nullableText($values, $columns['tax_id']),
                    'address' => $this->nullableText($values, $columns['address']),
                    'is_active_raw' => $this->text($values, $columns['is_active']),
                ];

                $rows[] = $row;
            }

            if ($rows === []) {
                throw new DomainException('هیچ ردیف معتبری در فایل پیدا نشد.');
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function entityType(string $value): ?PartyEntityType
    {
        $value = mb_strtolower(trim(Digits::toLatin($value)));

        if ($value === '' || in_array($value, ['individual', 'حقیقی', 'شخص حقیقی'], true)) {
            return PartyEntityType::Individual;
        }

        if (in_array($value, ['organization', 'حقوقی', 'شخص حقوقی'], true)) {
            return PartyEntityType::Organization;
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function roles(string $value): array
    {
        if (trim($value) === '') {
            return [];
        }

        $aliases = [
            'مشتری' => 'customer',
            'customer' => 'customer',
            'تأمین‌کننده' => 'supplier',
            'تامین‌کننده' => 'supplier',
            'تامین کننده' => 'supplier',
            'تأمین کننده' => 'supplier',
            'supplier' => 'supplier',
        ];

        return collect(preg_split('/[,|;\/]+/u', $value) ?: [])
            ->map(function (string $role) use ($aliases): string {
                $role = mb_strtolower(trim($role));

                return $aliases[$role] ?? $role;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function isActive(string $value): ?bool
    {
        $value = mb_strtolower(trim(Digits::toLatin($value)));

        if ($value === '' || in_array($value, ['1', 'true', 'yes', 'active', 'فعال'], true)) {
            return true;
        }

        if (in_array($value, ['0', 'false', 'no', 'inactive', 'غیرفعال'], true)) {
            return false;
        }

        return null;
    }

    /**
     * @param  array<int, string|null>  $values
     */
    private function text(array $values, int $index): string
    {
        return trim(Digits::toLatin((string) ($values[$index] ?? '')));
    }

    /**
     * @param  array<int, string|null>  $values
     */
    private function nullableText(array $values, int $index): ?string
    {
        $value = $this->text($values, $index);

        return $value === '' ? null : $value;
    }

    private function delimiter(string $line): string
    {
        $delimiters = [
            ',' => substr_count($line, ','),
            ';' => substr_count($line, ';'),
            "\t" => substr_count($line, "\t"),
        ];
        arsort($delimiters);

        return (string) array_key_first($delimiters);
    }

    /**
     * @return array<int, string>
     */
    private function headers(string $line, string $delimiter): array
    {
        $headers = str_getcsv($line, $delimiter, '"', '');

        return array_map(
            fn ($value): string => mb_strtolower(trim((string) $value, "\xEF\xBB\xBF \t\n\r\0\x0B")),
            $headers,
        );
    }

    /**
     * @param  array<int, string>  $headers
     * @return array{code: int, name: int, entity_type: int, roles: int, phone: int, email: int, national_id: int, tax_id: int, address: int, is_active: int}
     */
    private function columnMap(array $headers): array
    {
        $aliases = [
            'code' => ['code', 'کد', 'کد طرف‌حساب'],
            'name' => ['name', 'نام', 'نام طرف‌حساب'],
            'entity_type' => ['entity_type', 'entity', 'type', 'نوع', 'نوع شخص'],
            'roles' => ['roles', 'role', 'نقش', 'نقش‌ها'],
            'phone' => ['phone', 'mobile', 'تلفن', 'موبایل'],
            'email' => ['email', 'ایمیل'],
            'national_id' => ['national_id', 'national_code', 'کد ملی'],
            'tax_id' => ['tax_id', 'economic_code', 'کد اقتصادی'],
            'address' => ['address', 'آدرس', 'نشانی'],
            'is_active' => ['is_active', 'active', 'وضعیت', 'فعال'],
        ];
        $map = [];

        foreach ($aliases as $key => $names) {
            $index = array_search(true, array_map(
                fn (string $header): bool => in_array($header, $names, true),
                $headers,
            ), true);

            if ($index !== false) {
                $map[$key] = $index;
            }
        }

        foreach (['code', 'name', 'roles'] as $required) {
            if (! isset($map[$required])) {
                throw new DomainException("ستون {$required} در سربرگ فایل الزامی است.");
            }
        }

        $optional = ['entity_type', 'phone', 'email', 'national_id', 'tax_id', 'address', 'is_active'];
        $headerCount = count($headers);

        foreach ($optional as $key) {
            if (! isset($map[$key])) {
                $map[$key] = $headerCount;
            }
        }

        return $map;
    }
}
