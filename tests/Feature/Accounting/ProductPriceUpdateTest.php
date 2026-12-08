<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductPriceHistory;
use App\Models\ProductPriceImport;
use App\Models\User;
use App\Services\Products\ProductPriceUpdateService;
use Database\Seeders\AccountSeeder;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{manager: User}
 */
function priceUpdateContext(): array
{
    app(AccountSeeder::class)->run();

    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();

    return compact('manager');
}

function priceUpdateProduct(string $code, string $name, string $purchase, string $sale): Product
{
    return Product::query()->create([
        'code' => $code,
        'name' => $name,
        'unit' => 'عدد',
        'purchase_price' => $purchase,
        'sale_price' => $sale,
        'tax_rate' => 0,
        'is_active' => true,
    ]);
}

/**
 * @param  array<int, array<string, string>>  $rows
 */
function priceUpdateCsv(array $rows, string $headers = 'code,purchase_price,sale_price'): UploadedFile
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, explode(',', $headers));

    foreach ($rows as $row) {
        fputcsv($handle, [
            $row['code'] ?? '',
            $row['purchase_price'] ?? '',
            $row['sale_price'] ?? '',
        ]);
    }

    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    return UploadedFile::fake()->createWithContent('prices.csv', $csv);
}

it('previews price changes without writing data', function () {
    priceUpdateContext();
    priceUpdateProduct('SKU-A', 'کالای الف', '1000', '1500');
    priceUpdateProduct('SKU-B', 'کالای ب', '2000', '2500');
    $file = priceUpdateCsv([
        ['code' => 'SKU-A', 'purchase_price' => '1200', 'sale_price' => '1800'],
        ['code' => 'SKU-B', 'purchase_price' => '', 'sale_price' => '2500'],
    ]);

    $preview = app(ProductPriceUpdateService::class)->preview($file);

    expect($preview['summary'])->toBe([
        'total' => 2,
        'valid' => 2,
        'invalid' => 0,
        'changed' => 1,
    ])->and($preview['rows'][0]['current_purchase_price'])->toBe('1000.00')
        ->and($preview['rows'][0]['purchase_price'])->toBe('1200.00')
        ->and($preview['rows'][0]['changed'])->toBeTrue()
        ->and($preview['rows'][1]['purchase_price'])->toBe('2000.00')
        ->and($preview['rows'][1]['sale_price'])->toBe('2500.00')
        ->and($preview['rows'][1]['changed'])->toBeFalse()
        ->and(Product::query()->where('code', 'SKU-A')->value('purchase_price'))->toBe('1000.00')
        ->and(ProductPriceHistory::query()->count())->toBe(0)
        ->and(ProductPriceImport::query()->count())->toBe(0);
});

it('applies a bulk price update with history and audit', function () {
    $context = priceUpdateContext();
    priceUpdateProduct('SKU-A', 'کالای الف', '1000', '1500');
    priceUpdateProduct('SKU-B', 'کالای ب', '2000', '2500');
    $file = priceUpdateCsv([
        ['code' => 'SKU-A', 'purchase_price' => '1200', 'sale_price' => '1800'],
        ['code' => 'SKU-B', 'purchase_price' => '2000', 'sale_price' => '2500'],
    ]);

    $batch = app(ProductPriceUpdateService::class)->update($file, $context['manager']);
    $product = Product::query()->where('code', 'SKU-A')->firstOrFail();

    expect($batch->rows_count)->toBe(2)
        ->and($batch->changed_count)->toBe(1)
        ->and(ProductPriceImport::query()->count())->toBe(1)
        ->and($product->purchase_price)->toBe('1200.00')
        ->and($product->sale_price)->toBe('1800.00')
        ->and($product->version)->toBe(1)
        ->and(ProductPriceHistory::query()->where('product_id', $product->id)->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'price_updated')->count())->toBe(1);
});

it('reports row-level price errors', function () {
    priceUpdateContext();
    priceUpdateProduct('SKU-EXISTING', 'کالای موجود', '1000', '1500');
    $file = priceUpdateCsv([
        ['code' => '', 'purchase_price' => '100'],
        ['code' => 'MISSING-SKU', 'purchase_price' => '100'],
        ['code' => 'SKU-DUP', 'purchase_price' => '100'],
        ['code' => 'SKU-DUP', 'purchase_price' => '200'],
        ['code' => 'SKU-EXISTING', 'purchase_price' => ''],
        ['code' => 'SKU-EXISTING', 'purchase_price' => '-10'],
        ['code' => 'SKU-EXISTING', 'purchase_price' => 'abc'],
    ]);

    $preview = app(ProductPriceUpdateService::class)->preview($file);

    expect($preview['summary']['invalid'])->toBe(7)
        ->and($preview['rows'][0]['errors'])->toContain('کد کالا الزامی است.')
        ->and($preview['rows'][1]['errors'])->toContain('کالایی با این کد پیدا نشد.')
        ->and($preview['rows'][2]['errors'])->toContain('این کد کالا در فایل تکراری است.')
        ->and($preview['rows'][4]['errors'])->toContain('حداقل یکی از قیمت خرید یا فروش را وارد کنید.')
        ->and($preview['rows'][5]['errors'])->toContain('مقدار purchase_price نمی‌تواند منفی باشد.')
        ->and($preview['rows'][6]['errors'])->toContain('مقدار purchase_price عددی نیست.');
});

it('refuses a file with any invalid row and writes nothing', function () {
    $context = priceUpdateContext();
    priceUpdateProduct('SKU-A', 'کالای الف', '1000', '1500');
    $file = priceUpdateCsv([
        ['code' => 'SKU-A', 'purchase_price' => '1200'],
        ['code' => '', 'purchase_price' => '100'],
    ]);

    expect(fn () => app(ProductPriceUpdateService::class)->update($file, $context['manager']))
        ->toThrow(DomainException::class)
        ->and(Product::query()->where('code', 'SKU-A')->value('purchase_price'))->toBe('1000.00')
        ->and(ProductPriceHistory::query()->count())->toBe(0)
        ->and(ProductPriceImport::query()->count())->toBe(0);
});

it('refuses a file where nothing changes', function () {
    $context = priceUpdateContext();
    priceUpdateProduct('SKU-A', 'کالای الف', '1000', '1500');
    $file = priceUpdateCsv([
        ['code' => 'SKU-A', 'purchase_price' => '1000', 'sale_price' => '1500'],
    ]);

    expect(fn () => app(ProductPriceUpdateService::class)->update($file, $context['manager']))
        ->toThrow(DomainException::class);

    expect(ProductPriceImport::query()->count())->toBe(0);
});

it('rejects importing the same price file twice', function () {
    $context = priceUpdateContext();
    priceUpdateProduct('SKU-A', 'کالای الف', '1000', '1500');
    $file = priceUpdateCsv([
        ['code' => 'SKU-A', 'purchase_price' => '1200'],
    ]);
    $service = app(ProductPriceUpdateService::class);
    $service->update($file, $context['manager']);

    expect(fn () => $service->update($file, $context['manager']))
        ->toThrow(DomainException::class);
});

it('renders the price update page and provides preview and commit endpoints', function () {
    $context = priceUpdateContext();
    priceUpdateProduct('SKU-HTTP', 'کالای HTTP', '1000', '1500');

    $this->actingAs($context['manager'])
        ->get(route('product-price-import.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('products/PriceUpdate'));

    $this->actingAs($context['manager'])
        ->post(route('product-price-import.preview'), [
            'file' => priceUpdateCsv([
                ['code' => 'SKU-HTTP', 'purchase_price' => '1300'],
            ]),
        ])
        ->assertOk()
        ->assertJsonPath('summary.valid', 1)
        ->assertJsonPath('summary.invalid', 0)
        ->assertJsonPath('summary.changed', 1);

    $this->actingAs($context['manager'])
        ->post(route('product-price-import.store'), [
            'file' => priceUpdateCsv([
                ['code' => 'SKU-HTTP', 'purchase_price' => '1400'],
            ]),
        ])
        ->assertRedirect(route('products.index'))
        ->assertSessionHasNoErrors();

    expect(Product::query()->where('code', 'SKU-HTTP')->value('purchase_price'))->toBe('1400.00');
});

it('protects price updates from cashiers', function () {
    $context = priceUpdateContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('product-price-import.create'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('product-price-import.store'), [])
        ->assertForbidden();
});
