<?php

namespace App\Services\Products;

use App\Enums\ProductStockPolicy;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImport;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use App\Support\Decimal;
use App\Support\Digits;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class ProductImportService
{
    public function __construct(
        private readonly ProductManagementService $products,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array{rows: array<int, array<string, mixed>>, summary: array{total: int, valid: int, invalid: int}}
     */
    public function preview(UploadedFile $file): array
    {
        $this->assertNewFile($file);

        return $this->analyze($file);
    }

    public function import(UploadedFile $file, User $actor): ProductImport
    {
        $hash = $this->fileHash($file);
        $this->assertNewFile($file, $hash);
        $analysis = $this->analyze($file);

        if ($analysis['summary']['invalid'] > 0) {
            throw new DomainException(
                "فایل دارای {$analysis['summary']['invalid']} ردیف خطا است؛ ابتدا پیش‌نمایش را اصلاح کنید.",
            );
        }

        try {
            return DB::transaction(function () use ($file, $hash, $analysis, $actor): ProductImport {
                $batch = ProductImport::query()->create([
                    'file_name' => $file->getClientOriginalName(),
                    'file_hash' => $hash,
                    'rows_count' => $analysis['summary']['total'],
                    'status' => 'completed',
                    'created_by' => $actor->id,
                ]);

                foreach ($analysis['rows'] as $row) {
                    $this->products->create($this->productData($row), $actor);
                }

                $this->audit->record(
                    'product_import_committed',
                    $batch,
                    [],
                    [
                        'file_name' => $batch->file_name,
                        'rows_count' => $batch->rows_count,
                    ],
                    "ورود گروهی {$batch->rows_count} کالا",
                );

                return $batch->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('این فایل قبلاً وارد شده یا کد/بارکد تکراری دارد.');
        }
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, summary: array{total: int, valid: int, invalid: int}}
     */
    private function analyze(UploadedFile $file): array
    {
        $rows = $this->readRows($file);
        $identifiers = [];

        foreach ($rows as $row) {
            foreach (array_filter([$row['code'], $row['barcode']]) as $identifier) {
                $identifiers[] = $identifier;
            }
        }

        $identifierCounts = array_count_values($identifiers);
        $existing = Product::query()
            ->where(function ($query) use ($identifiers): void {
                $query->whereIn('code', $identifiers)->orWhereIn('barcode', $identifiers);
            })
            ->get(['code', 'barcode']);
        $existingIdentifiers = [];

        foreach ($existing as $product) {
            foreach (array_filter([$product->code, $product->barcode]) as $identifier) {
                $existingIdentifiers[$identifier] = true;
            }
        }

        $categoryCodes = collect($rows)
            ->pluck('category_code')
            ->filter()
            ->unique()
            ->values();
        $categories = ProductCategory::query()
            ->whereIn('code', $categoryCodes->all())
            ->get(['id', 'code'])
            ->keyBy('code');

        foreach ($rows as &$row) {
            $errors = [];
            $code = $row['code'];
            $barcode = $row['barcode'];
            $itemType = $this->itemType($row['item_type_raw']);

            if ($code === '') {
                $errors[] = 'کد کالا الزامی است.';
            } else {
                if (mb_strlen($code) > 50) {
                    $errors[] = 'کد کالا حداکثر ۵۰ نویسه است.';
                }

                if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/u', $code) !== 1) {
                    $errors[] = 'کد کالا فقط می‌تواند شامل حروف، اعداد، خط تیره و زیرخط باشد.';
                }

                if (($identifierCounts[$code] ?? 0) > 1) {
                    $errors[] = 'این کد/بارکد در فایل تکراری است.';
                }

                if (isset($existingIdentifiers[$code])) {
                    $errors[] = 'این کد قبلاً برای کالای دیگری ثبت شده است.';
                }
            }

            if ($barcode !== null) {
                if (mb_strlen($barcode) > 64) {
                    $errors[] = 'بارکد حداکثر ۶۴ نویسه است.';
                }

                if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_-]*$/u', $barcode) !== 1) {
                    $errors[] = 'بارکد فقط می‌تواند شامل حروف، اعداد، خط تیره و زیرخط باشد.';
                }

                if (($identifierCounts[$barcode] ?? 0) > 1) {
                    $errors[] = 'این کد/بارکد در فایل تکراری است.';
                }

                if (isset($existingIdentifiers[$barcode])) {
                    $errors[] = 'این بارکد قبلاً برای کالای دیگری ثبت شده است.';
                }
            }

            if ($row['name'] === '') {
                $errors[] = 'نام کالا الزامی است.';
            } elseif (mb_strlen($row['name']) > 180) {
                $errors[] = 'نام کالا حداکثر ۱۸۰ نویسه است.';
            }

            if ($itemType === null) {
                $errors[] = 'نوع کالا باید stock، non_stock یا service باشد.';
            }

            if ($row['track_batches'] === null || $row['track_serials'] === null) {
                $errors[] = 'مقدار ردیابی سری ساخت/سریال باید true/false باشد.';
            } elseif ($itemType !== null && $itemType !== 'stock'
                && ($row['track_batches'] || $row['track_serials'])) {
                $errors[] = 'کالای غیرانباری یا خدمت نمی‌تواند ردیابی داشته باشد.';
            }

            $stockPolicy = $this->stockPolicy($row['stock_policy_raw']);

            if ($stockPolicy === null) {
                $errors[] = 'سیاست موجودی باید simple یا min_max باشد.';
            }

            $category = null;

            if ($row['category_code'] !== null) {
                $category = $categories->get($row['category_code']);

                if ($category === null) {
                    $errors[] = 'کد دسته‌بندی پیدا نشد.';
                }
            }

            foreach ([
                'purchase_price' => 2,
                'sale_price' => 2,
                'tax_rate' => 2,
                'reorder_level' => 3,
                'safety_stock' => 3,
                'reorder_quantity' => 3,
            ] as $field => $scale) {
                $row[$field] = $this->numeric($row[$field.'_raw'], $scale, $errors, $field);
            }

            if ($row['tax_rate'] !== null
                && (Decimal::compare($row['tax_rate'], '0', 2) < 0
                    || Decimal::compare($row['tax_rate'], '100', 2) > 0)) {
                $errors[] = 'نرخ مالیات باید بین صفر و صد باشد.';
            }

            $row['max_stock'] = $this->numeric($row['max_stock_raw'], 3, $errors, 'max_stock', true);

            if ($row['max_stock'] !== null && $row['reorder_level'] !== null
                && Decimal::compare($row['max_stock'], $row['reorder_level'], 3) < 0) {
                $errors[] = 'حداکثر موجودی نمی‌تواند کمتر از نقطه سفارش باشد.';
            }

            $isActive = $this->boolean($row['is_active_raw']);

            if ($isActive === null) {
                $errors[] = 'وضعیت فعال باید true/false یا فعال/غیرفعال باشد.';
            }

            if ($row['description'] !== null && mb_strlen($row['description']) > 2000) {
                $errors[] = 'توضیحات حداکثر ۲۰۰۰ نویسه است.';
            }

            $row['item_type'] = $itemType ?? 'stock';
            $row['stock_policy'] = $stockPolicy ?? ProductStockPolicy::Simple->value;
            $row['category_id'] = $category?->id;
            $row['is_active'] = $isActive ?? true;
            $row['unit'] = $row['unit'] === '' ? 'عدد' : $row['unit'];
            $row['errors'] = $errors;
            $row['valid'] = $errors === [];
        }

        unset($row);

        $invalid = count(array_filter($rows, fn (array $row): bool => ! $row['valid']));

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
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function productData(array $row): array
    {
        return [
            'code' => $row['code'],
            'name' => $row['name'],
            'unit' => $row['unit'],
            'category_id' => $row['category_id'],
            'barcode' => $row['barcode'],
            'item_type' => $row['item_type'],
            'purchase_price' => $row['purchase_price'],
            'sale_price' => $row['sale_price'],
            'tax_rate' => $row['tax_rate'],
            'reorder_level' => $row['reorder_level'],
            'safety_stock' => $row['safety_stock'],
            'reorder_quantity' => $row['reorder_quantity'],
            'max_stock' => $row['max_stock'],
            'stock_policy' => $row['stock_policy'],
            'track_batches' => (bool) $row['track_batches'],
            'track_serials' => (bool) $row['track_serials'],
            'description' => $row['description'],
            'is_active' => $row['is_active'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readRows(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw new DomainException('فایل ورود گروهی کالا قابل خواندن نیست.');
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
                    throw new DomainException('حداکثر ۱۰۰۰ کالا در هر فایل قابل ورود است.');
                }

                $rows[] = [
                    'row_number' => $lineNumber,
                    'code' => $this->text($values, $columns['code']),
                    'name' => $this->text($values, $columns['name']),
                    'unit' => $this->text($values, $columns['unit']),
                    'category_code' => $this->nullableText($values, $columns['category_code']),
                    'barcode' => $this->nullableText($values, $columns['barcode']),
                    'item_type_raw' => $this->text($values, $columns['item_type']),
                    'purchase_price_raw' => $this->text($values, $columns['purchase_price']),
                    'sale_price_raw' => $this->text($values, $columns['sale_price']),
                    'tax_rate_raw' => $this->text($values, $columns['tax_rate']),
                    'reorder_level_raw' => $this->text($values, $columns['reorder_level']),
                    'safety_stock_raw' => $this->text($values, $columns['safety_stock']),
                    'reorder_quantity_raw' => $this->text($values, $columns['reorder_quantity']),
                    'max_stock_raw' => $this->text($values, $columns['max_stock']),
                    'stock_policy_raw' => $this->text($values, $columns['stock_policy']),
                    'track_batches' => $this->boolean($this->text($values, $columns['track_batches'])),
                    'track_serials' => $this->boolean($this->text($values, $columns['track_serials'])),
                    'description' => $this->nullableText($values, $columns['description']),
                    'is_active_raw' => $this->text($values, $columns['is_active']),
                ];
            }

            if ($rows === []) {
                throw new DomainException('هیچ ردیف معتبری در فایل پیدا نشد.');
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private function itemType(string $value): ?string
    {
        $value = mb_strtolower(trim($value));

        return match ($value) {
            '', 'stock', 'انباری' => 'stock',
            'non_stock', 'غیرانباری', 'غیر انباری' => 'non_stock',
            'service', 'خدمت' => 'service',
            default => null,
        };
    }

    private function stockPolicy(string $value): ?string
    {
        $value = mb_strtolower(trim($value));

        return match ($value) {
            '', 'simple', 'ساده' => ProductStockPolicy::Simple->value,
            'min_max', 'minmax', 'حداقل و حداکثر' => ProductStockPolicy::MinMax->value,
            default => null,
        };
    }

    private function boolean(string $value): ?bool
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
     * @param  array<int, string>  $errors
     */
    private function numeric(
        string $value,
        int $scale,
        array &$errors,
        string $field,
        bool $nullable = false,
    ): ?string {
        if ($value === '') {
            if ($nullable) {
                return null;
            }

            return '0.00';
        }

        try {
            $number = Decimal::normalize(Digits::normalizeNumber($value), $scale);
        } catch (\Throwable) {
            $errors[] = "مقدار {$field} عددی نیست.";

            return $nullable ? null : '0.00';
        }

        if (Decimal::compare($number, '0', $scale) < 0) {
            $errors[] = "مقدار {$field} نمی‌تواند منفی باشد.";
        }

        return $number;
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
     * @return array<string, int>
     */
    private function columnMap(array $headers): array
    {
        $aliases = [
            'code' => ['code', 'کد', 'کد کالا'],
            'name' => ['name', 'نام', 'نام کالا'],
            'unit' => ['unit', 'واحد'],
            'category_code' => ['category_code', 'category', 'کد دسته', 'دسته'],
            'barcode' => ['barcode', 'بارکد'],
            'item_type' => ['item_type', 'type', 'نوع', 'نوع کالا'],
            'purchase_price' => ['purchase_price', 'قیمت خرید', 'بهای خرید'],
            'sale_price' => ['sale_price', 'قیمت فروش', 'بهای فروش'],
            'tax_rate' => ['tax_rate', 'مالیات', 'نرخ مالیات'],
            'reorder_level' => ['reorder_level', 'نقطه سفارش'],
            'safety_stock' => ['safety_stock', 'موجودی ایمن'],
            'reorder_quantity' => ['reorder_quantity', 'مقدار سفارش'],
            'max_stock' => ['max_stock', 'حداکثر موجودی'],
            'stock_policy' => ['stock_policy', 'سیاست موجودی'],
            'track_batches' => ['track_batches', 'سری ساخت'],
            'track_serials' => ['track_serials', 'سریال', 'شماره سریال'],
            'description' => ['description', 'توضیحات', 'شرح'],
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

        foreach (['code', 'name'] as $required) {
            if (! isset($map[$required])) {
                throw new DomainException("ستون {$required} در سربرگ فایل الزامی است.");
            }
        }

        $headerCount = count($headers);

        foreach (array_keys($aliases) as $key) {
            if (! isset($map[$key])) {
                $map[$key] = $headerCount;
            }
        }

        return $map;
    }

    private function assertNewFile(UploadedFile $file, ?string $hash = null): void
    {
        $hash ??= $this->fileHash($file);

        if (ProductImport::query()->where('file_hash', $hash)->exists()) {
            throw new DomainException('این فایل قبلاً وارد شده است.');
        }
    }

    private function fileHash(UploadedFile $file): string
    {
        $hash = hash_file('sha256', $file->getRealPath()) ?: '';

        if ($hash === '') {
            throw new DomainException('محاسبهٔ checksum فایل انجام نشد.');
        }

        return $hash;
    }
}
