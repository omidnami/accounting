<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\StoreSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function companySettingsContext(): array
{
    app(StoreSeeder::class)->run();
    $manager = User::factory()->create(['role' => UserRole::Manager]);
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();

    return compact('manager', 'store');
}

function companyLogoUpload(string $name = 'logo.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
    ));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function companySettingsPayload(array $overrides = []): array
{
    return array_replace([
        'name' => 'فروشگاه اصلی',
        'legal_name' => 'شرکت نمونه',
        'phone' => '02100000000',
        'email' => 'info@example.test',
        'national_id' => '12345678901',
        'tax_id' => 'TAX-100',
        'address' => 'تهران، خیابان نمونه',
        'timezone' => 'Asia/Tehran',
    ], $overrides);
}

it('shows company settings to managers and protects them from cashiers', function () {
    $context = companySettingsContext();

    $this->actingAs($context['manager'])
        ->get(route('company-settings.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Company')
            ->where('store.id', $context['store']->id)
            ->where('store.name', $context['store']->name)
            ->has('timezones')
            ->has('currencies')
            ->where('can_change_base', true));

    $cashier = User::factory()->create(['role' => UserRole::Cashier]);

    $this->actingAs($cashier)
        ->get(route('company-settings.edit'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('company-settings.update'), companySettingsPayload([
            '_method' => 'put',
        ]))
        ->assertForbidden();
});

it('updates company identity and records an audit event', function () {
    $context = companySettingsContext();

    $this->actingAs($context['manager'])
        ->post(route('company-settings.update'), companySettingsPayload([
            '_method' => 'put',
            'name' => 'فروشگاه تغییرکرده',
            'legal_name' => 'شرکت حقوقی جدید',
            'timezone' => 'Europe/Berlin',
        ]))
        ->assertRedirect(route('company-settings.edit'))
        ->assertSessionHasNoErrors();

    $store = $context['store']->refresh();

    expect($store->name)->toBe('فروشگاه تغییرکرده')
        ->and($store->legal_name)->toBe('شرکت حقوقی جدید')
        ->and($store->national_id)->toBe('12345678901')
        ->and($store->timezone)->toBe('Europe/Berlin')
        ->and(AuditLog::query()
            ->where('event', 'store_settings_updated')
            ->where('auditable_id', $store->id)
            ->exists())->toBeTrue();
});

it('uploads, serves and removes the company logo', function () {
    Storage::fake('local');
    $context = companySettingsContext();

    $this->actingAs($context['manager'])
        ->post(route('company-settings.update'), companySettingsPayload([
            '_method' => 'put',
            'logo' => companyLogoUpload(),
        ]))
        ->assertRedirect(route('company-settings.edit'))
        ->assertSessionHasNoErrors();

    $store = $context['store']->refresh();

    expect($store->logo_path)->toStartWith('store-logos/');
    $logoPath = $store->logo_path;
    Storage::disk('local')->assertExists($logoPath);

    $this->actingAs($context['manager'])
        ->get($store->logoUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($context['manager'])
        ->post(route('company-settings.update'), companySettingsPayload([
            '_method' => 'put',
            'logo' => companyLogoUpload('replacement.png'),
        ]))
        ->assertRedirect(route('company-settings.edit'))
        ->assertSessionHasNoErrors();

    $store->refresh();
    expect($store->logo_path)->not->toBe($logoPath);
    Storage::disk('local')->assertExists($store->logo_path);
    Storage::disk('local')->assertMissing($logoPath);
    $logoPath = $store->logo_path;

    $this->actingAs($context['manager'])
        ->post(route('company-settings.update'), companySettingsPayload([
            '_method' => 'put',
            'remove_logo' => '1',
        ]))
        ->assertRedirect(route('company-settings.edit'))
        ->assertSessionHasNoErrors();

    expect($store->refresh()->logo_path)->toBeNull();
    Storage::disk('local')->assertMissing($logoPath);
});

it('restricts logo access to users who can view sales or manage the store', function () {
    Storage::fake('local');
    $context = companySettingsContext();

    Storage::disk('local')->put('store-logos/logo.png', base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
    ));
    $context['store']->update(['logo_path' => 'store-logos/logo.png']);
    $logoUrl = $context['store']->logoUrl();

    $cashier = User::factory()->create(['role' => UserRole::Cashier]);
    $warehouseUser = User::factory()->create(['role' => UserRole::Warehouse]);

    $this->actingAs($cashier)->get($logoUrl)->assertOk();
    $this->actingAs($warehouseUser)->get($logoUrl)->assertForbidden();
});

it('rejects invalid logo files without changing the current logo', function () {
    Storage::fake('local');
    $context = companySettingsContext();

    $this->actingAs($context['manager'])
        ->post(route('company-settings.update'), companySettingsPayload([
            '_method' => 'put',
            'logo' => UploadedFile::fake()->createWithContent(
                'unsafe.svg',
                '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            ),
        ]))
        ->assertSessionHasErrors('logo');

    expect($context['store']->refresh()->logo_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles('store-logos'))->toBe([]);
});
