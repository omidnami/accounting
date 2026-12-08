<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductPriceImport;
use App\Models\User;
use App\Services\Audit\AuditLogService;
use App\Support\Decimal;
use App\Support\Digits;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class ProductPriceUpdateService
{
    public function __construct(
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array{rows: array<int, array<string, mixed>>, summary: array{total: int, valid: int, invalid: int, changed: int}}
     */
    public function preview(UploadedFile $file): array
    {
        $this->assertNewFile($file);

        return $this->analyze($file);
    }

    public function update(UploadedFile $file, User $actor): ProductPriceImport
    {
        $hash = $this->fileHash($file);
        $this->assertNewFile($file, $hash);
        $analysis = $this->analyze($file);

        if ($analysis['summary']['invalid'] > 0) {
            throw new DomainException(
                "فایل دارای {$analysis['summary']['invalid']} ردیف خطا است؛ ابتدا پیش‌نمایش را اصلاح کنید.",
            );
        }

        if ($analysis['summary']['changed'] === 0) {
            throw new DomainException('هیچ قیمت جدیدی نسبت به قیمت فعلی تغییر نمی‌کند.');
        }

        try {
            return DB::transaction(function () use ($file, $hash, $analysis, $actor): ProductPriceImport {
                $batch = ProductPriceImport::query()->create([
                    'file_name' => $file->getClientOriginalName(),
                    'file_hash' => $hash,
                    'rows_count' => $analysis['summary']['total'],
                    'changed_count' => $analysis['summary']['changed'],
                    'created_by' => $actor->id,
                ]);

                foreach ($analysis['rows'] as $row) {
                    if (! $row['changed']) {
                        continue;
                    }

                    $product = Product::query()
                        ->whereKey($row['product_id'])
                        ->lockForUpdate()
                        ->firstOrFail();
                    $oldPurchase = Decimal::normalize($product->purchase_price, 2);
                    $oldSale = Decimal::normalize($product->sale_price, 2);

                    $product->update([
                        'purchase_price' => $row['purchase_price'],
                        'sale_price' => $row['sale_price'],
                        'version' => (int) $product->version + 1,
                    ]);

                    ProductPriceHistory::query()->create([
                        'product_id' => $product->id,
                        'purchase_price' => $product->purchase_price,
                        'sale_price' => $product->sale_price,
                        'source' => 'bulk',
                        'changed_by' => $actor->id,
                        'effective_at' => now(),
                    ]);

                    $this->audit->record(
                        'price_updated',
                        $product,
                        ['purchase_price' => $oldPurchase, 'sale_price' => $oldSale],
                        ['purchase_price' => $row['purchase_price'], 'sale_price' => $row['sale_price']],
                        "تغییر گروهی قیمت {$product->code}",
                    );
                }

                return $batch->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw new DomainException('این فایل قبلاً وارد شده است.');
        }
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, summary: array{total: int, valid: int, invalid: int, changed: int}}
     */
    private function analyze(UploadedFile $file): array
    {
        $rows = $this->readRows($file);
        $codeCounts = array_count_values(array_map(
            fn (array $row): string => $row['code'],
            $rows,
        ));
        $products = Product::query()
            ->whereIn('code', array_keys($codeCounts))
            ->get(['id', 'code', 'name', 'purchase_price', 'sale_price'])
            ->keyBy('code');

        foreach ($rows as &$row) {
            $errors = [];
            $product = $products->get($row['code']);

            if ($row['code'] === '') {
                $errors[] = 'کد کالا الزامی است.';
            } elseif (($codeCounts[$row['code']] ?? 0) > 1) {
                $errors[] = 'این کد کالا در فایل تکراری است.';
            } elseif ($product === null) {
                $errors[] = 'کالایی با این کد پیدا نشد.';
            }

            $purchase = $this->price($row['purchase_price_raw'], 'purchase_price', $errors);
            $sale = $this->price($row['sale_price_raw'], 'sale_price', $errors);

            if (($row['purchase_price_raw'] === '' && $row['sale_price_raw'] === '')) {
                $errors[] = 'حداقل یکی از قیمت خرید یا فروش را وارد کنید.';
            }

            if ($product !== null) {
                $purchase = $purchase ?? Decimal::normalize($product->purchase_price, 2);
                $sale = $sale ?? Decimal::normalize($product->sale_price, 2);
                $row['product_id'] = $product->id;
                $row['product_name'] = $product->name;
                $row['current_purchase_price'] = Decimal::normalize($product->purchase_price, 2);
                $row['current_sale_price'] = Decimal::normalize($product->sale_price, 2);
                $row['changed'] = Decimal::compare($purchase, $row['current_purchase_price'], 2) !== 0
                    || Decimal::compare($sale, $row['current_sale_price'], 2) !== 0;
            } else {
                $row['product_id'] = null;
                $row['product_name'] = null;
                $row['current_purchase_price'] = null;
                $row['current_sale_price'] = null;
                $row['changed'] = false;
            }

            $row['purchase_price'] = $purchase;
            $row['sale_price'] = $sale;
            $row['errors'] = $errors;
            $row['valid'] = $errors === [];
        }

        unset($row);

        $invalid = count(array_filter($rows, fn (array $row): bool => ! $row['valid']));
        $changed = count(array_filter($rows, fn (array $row): bool => $row['valid'] && $row['changed']));

        return [
            'rows' => $rows,
            'summary' => [
                'total' => count($rows),
                'valid' => count($rows) - $invalid,
                'invalid' => $invalid,
                'changed' => $changed,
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
            throw new DomainException('فایل تغییر قیمت قابل خواندن نیست.');
        }

        try {
            $firstLine = fgets($handle);

            if ($firstLine === false) {
                throw new DomainException('فایل تغییر قیمت خالی است.');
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
                    throw new DomainException('حداکثر ۱۰۰۰ کالا در هر فایل تغییر قیمت مجاز است.');
                }

                $rows[] = [
                    'row_number' => $lineNumber,
                    'code' => trim(Digits::toLatin((string) ($values[$columns['code']] ?? ''))),
                    'purchase_price_raw' => trim((string) ($values[$columns['purchase_price']] ?? '')),
                    'sale_price_raw' => trim((string) ($values[$columns['sale_price']] ?? '')),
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

    /**
     * @param  array<int, string>  $errors
     */
    private function price(string $value, string $field, array &$errors): ?string
    {
        if ($value === '') {
            return null;
        }

        try {
            $price = Decimal::normalize(Digits::normalizeNumber($value), 2);
        } catch (\Throwable) {
            $errors[] = "مقدار {$field} عددی نیست.";

            return null;
        }

        if (Decimal::compare($price, '0', 2) < 0) {
            $errors[] = "مقدار {$field} نمی‌تواند منفی باشد.";
        }

        return $price;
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
     * @return array{code: int, purchase_price: int, sale_price: int}
     */
    private function columnMap(array $headers): array
    {
        $aliases = [
            'code' => ['code', 'کد', 'کد کالا'],
            'purchase_price' => ['purchase_price', 'قیمت خرید', 'بهای خرید'],
            'sale_price' => ['sale_price', 'قیمت فروش', 'بهای فروش'],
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

        if (! isset($map['code'])) {
            throw new DomainException('ستون code در سربرگ فایل الزامی است.');
        }

        if (! isset($map['purchase_price']) && ! isset($map['sale_price'])) {
            throw new DomainException('فایل باید حداقل یکی از ستون‌های purchase_price یا sale_price را داشته باشد.');
        }

        $headerCount = count($headers);

        foreach (['purchase_price', 'sale_price'] as $key) {
            if (! isset($map[$key])) {
                $map[$key] = $headerCount;
            }
        }

        return $map;
    }

    private function assertNewFile(UploadedFile $file, ?string $hash = null): void
    {
        $hash ??= $this->fileHash($file);

        if (ProductPriceImport::query()->where('file_hash', $hash)->exists()) {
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
