<?php

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImport;
use App\Models\ProductPriceHistory;
use App\Models\Store;
use App\Models\User;
use App\Services\Products\ProductImportService;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, manager: User, category: ProductCategory}
 */
function productImportContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();
    $category = ProductCategory::query()->create([
        'code' => 'CAT-IMPORT',
        'name' => 'دستهٔ ورود گروهی',
        'is_active' => true,
    ]);

    return compact('store', 'manager', 'category');
}

/**
 * @param  array<int, array<string, string>>  $rows
 */
function productImportCsv(array $rows): UploadedFile
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, [
        'code',
        'name',
        'unit',
        'category_code',
        'barcode',
        'item_type',
        'purchase_price',
        'sale_price',
        'tax_rate',
        'reorder_level',
        'safety_stock',
        'reorder_quantity',
        'max_stock',
        'stock_policy',
        'track_batches',
        'track_serials',
        'description',
        'is_active',
    ]);

    foreach ($rows as $row) {
        fputcsv($handle, [
            $row['code'] ?? '',
            $row['name'] ?? '',
            $row['unit'] ?? '',
            $row['category_code'] ?? '',
            $row['barcode'] ?? '',
            $row['item_type'] ?? '',
            $row['purchase_price'] ?? '',
            $row['sale_price'] ?? '',
            $row['tax_rate'] ?? '',
            $row['reorder_level'] ?? '',
            $row['safety_stock'] ?? '',
            $row['reorder_quantity'] ?? '',
            $row['max_stock'] ?? '',
            $row['stock_policy'] ?? '',
            $row['track_batches'] ?? '',
            $row['track_serials'] ?? '',
            $row['description'] ?? '',
            $row['is_active'] ?? '',
        ]);
    }

    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    return UploadedFile::fake()->createWithContent('products.csv', $csv);
}

/**
 * @param  array<string, mixed>  $context
 * @return array<string, string>
 */
function productImportRow(array $context, array $overrides = []): array
{
    return array_replace([
        'code' => 'SKU-IMPORT-1',
        'name' => 'کالای وارداتی',
        'unit' => 'عدد',
        'category_code' => $context['category']->code,
        'item_type' => 'stock',
        'purchase_price' => '1000',
        'sale_price' => '1500',
        'tax_rate' => '10',
        'reorder_level' => '5',
        'safety_stock' => '0',
        'reorder_quantity' => '10',
        'stock_policy' => 'simple',
        'track_batches' => 'false',
        'track_serials' => 'false',
        'is_active' => 'true',
    ], $overrides);
}

it('previews valid products without writing data', function () {
    $context = productImportContext();
    $file = productImportCsv([
        productImportRow($context),
        productImportRow($context, [
            'code' => 'SKU-IMPORT-2',
            'name' => 'کالای دوم',
            'barcode' => 'BAR-IMPORT-2',
            'item_type' => 'service',
            'track_batches' => 'false',
            'track_serials' => 'false',
        ]),
    ]);

    $preview = app(ProductImportService::class)->preview($file);

    expect($preview['summary'])->toBe([
        'total' => 2,
        'valid' => 2,
        'invalid' => 0,
    ])->and(Product::query()->count())->toBe(0);
});

it('imports products with unit, category and price history', function () {
    $context = productImportContext();
    $file = productImportCsv([productImportRow($context)]);

    $batch = app(ProductImportService::class)->import($file, $context['manager']);
    $product = Product::query()->where('code', 'SKU-IMPORT-1')->firstOrFail();

    expect($batch->rows_count)->toBe(1)
        ->and(ProductImport::query()->count())->toBe(1)
        ->and($product->name)->toBe('کالای وارداتی')
        ->and($product->category_id)->toBe($context['category']->id)
        ->and($product->unit)->toBe('عدد')
        ->and($product->purchase_price)->toBe('1000.00')
        ->and($product->sale_price)->toBe('1500.00')
        ->and(ProductPriceHistory::query()->where('product_id', $product->id)->count())->toBe(1);
});

it('reports row-level product errors', function () {
    $context = productImportContext();
    Product::query()->create([
        'code' => 'EXISTING-SKU',
        'name' => 'کالای موجود',
        'unit' => 'عدد',
        'purchase_price' => 0,
        'sale_price' => 0,
        'tax_rate' => 0,
        'is_active' => true,
    ]);
    $file = productImportCsv([
        productImportRow($context, ['code' => 'EXISTING-SKU']),
        productImportRow($context, ['code' => '', 'name' => '']),
        productImportRow($context, [
            'code' => 'DUP-SKU',
            'name' => 'اول',
        ]),
        productImportRow($context, [
            'code' => 'DUP-SKU',
            'name' => 'دوم',
        ]),
        productImportRow($context, [
            'code' => 'BAD-CATEGORY',
            'category_code' => 'MISSING-CATEGORY',
        ]),
        productImportRow($context, [
            'code' => 'BAD-TYPE',
            'item_type' => 'unknown',
        ]),
        productImportRow($context, [
            'code' => 'BAD-PRICE',
            'purchase_price' => '-5',
        ]),
    ]);

    $preview = app(ProductImportService::class)->preview($file);

    expect($preview['summary']['invalid'])->toBe(7)
        ->and($preview['rows'][0]['errors'])->toContain('این کد قبلاً برای کالای دیگری ثبت شده است.')
        ->and($preview['rows'][2]['errors'])->toContain('این کد/بارکد در فایل تکراری است.')
        ->and($preview['rows'][4]['errors'])->toContain('کد دسته‌بندی پیدا نشد.')
        ->and($preview['rows'][5]['errors'])->toContain('نوع کالا باید stock، non_stock یا service باشد.')
        ->and($preview['rows'][6]['errors'])->toContain('مقدار purchase_price نمی‌تواند منفی باشد.');
});

it('does not partially import a file with any invalid row', function () {
    $context = productImportContext();
    $before = Product::query()->count();
    $file = productImportCsv([
        productImportRow($context),
        productImportRow($context, ['code' => '', 'name' => '']),
    ]);

    expect(fn () => app(ProductImportService::class)->import(
        $file,
        $context['manager'],
    ))->toThrow(DomainException::class)
        ->and(Product::query()->count())->toBe($before);
});

it('rejects importing the same file twice', function () {
    $context = productImportContext();
    $file = productImportCsv([productImportRow($context)]);
    $service = app(ProductImportService::class);
    $service->import($file, $context['manager']);

    expect(fn () => $service->import($file, $context['manager']))
        ->toThrow(DomainException::class);
});

it('renders the product import page and provides preview and commit endpoints', function () {
    $context = productImportContext();
    $file = productImportCsv([productImportRow($context, ['code' => 'HTTP-SKU'])]);

    $this->actingAs($context['manager'])
        ->get(route('product-import.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('products/Import'));

    $this->actingAs($context['manager'])
        ->post(route('product-import.preview'), ['file' => $file])
        ->assertOk()
        ->assertJsonPath('summary.valid', 1)
        ->assertJsonPath('summary.invalid', 0);

    $this->actingAs($context['manager'])
        ->post(route('product-import.store'), [
            'file' => productImportCsv([productImportRow($context, ['code' => 'HTTP-SKU'])]),
        ])
        ->assertRedirect(route('products.index'))
        ->assertSessionHasNoErrors();

    expect(Product::query()->where('code', 'HTTP-SKU')->exists())->toBeTrue();
});

it('protects product import from cashiers', function () {
    $context = productImportContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('product-import.create'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('product-import.store'), [])
        ->assertForbidden();
});
