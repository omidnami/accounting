<?php

use App\Enums\UserRole;
use App\Models\Party;
use App\Models\Store;
use App\Models\User;
use App\Services\Parties\PartyImportService;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia;

/**
 * @return array{store: Store, manager: User}
 */
function partyImportContext(): array
{
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $manager = User::factory()->create();
    $manager->forceFill(['role' => UserRole::Manager, 'email_verified_at' => now()])->save();

    return compact('store', 'manager');
}

/**
 * @param  array<int, array<string, string>>  $rows
 */
function partyImportCsv(array $rows): UploadedFile
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, [
        'code',
        'name',
        'entity_type',
        'roles',
        'phone',
        'email',
        'national_id',
        'tax_id',
        'address',
        'is_active',
    ]);

    foreach ($rows as $row) {
        fputcsv($handle, [
            $row['code'] ?? '',
            $row['name'] ?? '',
            $row['entity_type'] ?? '',
            $row['roles'] ?? '',
            $row['phone'] ?? '',
            $row['email'] ?? '',
            $row['national_id'] ?? '',
            $row['tax_id'] ?? '',
            $row['address'] ?? '',
            $row['is_active'] ?? '',
        ]);
    }

    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);

    return UploadedFile::fake()->createWithContent('parties.csv', $csv);
}

it('previews valid parties without writing data', function () {
    $context = partyImportContext();
    $file = partyImportCsv([
        [
            'code' => 'CUST-IMPORT-1',
            'name' => 'مشتری وارداتی',
            'entity_type' => 'individual',
            'roles' => 'customer',
            'phone' => '09120000000',
        ],
        [
            'code' => 'SUP-IMPORT-1',
            'name' => 'تأمین‌کننده وارداتی',
            'entity_type' => 'organization',
            'roles' => 'تأمین‌کننده',
            'phone' => '02100000000',
        ],
    ]);

    $preview = app(PartyImportService::class)->preview($file, $context['store']);

    expect($preview['summary'])->toBe([
        'total' => 2,
        'valid' => 2,
        'invalid' => 0,
    ])->and($preview['rows'][0]['roles'])->toBe(['customer'])
        ->and($preview['rows'][1]['roles'])->toBe(['supplier'])
        ->and(Party::query()->count())->toBe(0);
});

it('imports parties with customer and supplier profiles and roles', function () {
    $context = partyImportContext();
    $file = partyImportCsv([
        [
            'code' => 'CUST-IMPORT-2',
            'name' => 'مشتری وارداتی',
            'entity_type' => 'individual',
            'roles' => 'customer',
        ],
        [
            'code' => 'SUP-IMPORT-2',
            'name' => 'تأمین‌کننده وارداتی',
            'entity_type' => 'organization',
            'roles' => 'customer,supplier',
            'is_active' => 'true',
        ],
    ]);

    $count = app(PartyImportService::class)->import($file, $context['store'], $context['manager']);

    $customer = Party::query()->where('code', 'CUST-IMPORT-2')->firstOrFail();
    $both = Party::query()->where('code', 'SUP-IMPORT-2')->firstOrFail();

    expect($count)->toBe(2)
        ->and($customer->customer)->not->toBeNull()
        ->and($customer->supplier)->toBeNull()
        ->and($customer->hasRole('customer'))->toBeTrue()
        ->and($both->customer)->not->toBeNull()
        ->and($both->supplier)->not->toBeNull()
        ->and($both->hasRole('customer'))->toBeTrue()
        ->and($both->hasRole('supplier'))->toBeTrue();
});

it('reports row-level errors for invalid parties', function () {
    $context = partyImportContext();
    Party::query()->create([
        'store_id' => $context['store']->id,
        'code' => 'EXISTING-PARTY',
        'entity_type' => 'individual',
        'name' => 'طرف موجود',
        'version' => 1,
    ]);
    $file = partyImportCsv([
        [
            'code' => 'EXISTING-PARTY',
            'name' => 'تکراری با دیتابیس',
            'roles' => 'customer',
        ],
        [
            'code' => '',
            'name' => '',
            'roles' => 'unknown-role',
            'email' => 'not-an-email',
        ],
        [
            'code' => 'DUP-IN-FILE',
            'name' => 'اول',
            'roles' => 'customer',
        ],
        [
            'code' => 'DUP-IN-FILE',
            'name' => 'دوم',
            'roles' => 'supplier',
        ],
    ]);

    $preview = app(PartyImportService::class)->preview($file, $context['store']);

    expect($preview['summary']['invalid'])->toBe(4)
        ->and($preview['summary']['valid'])->toBe(0)
        ->and($preview['rows'][0]['errors'])->toContain('این کد قبلاً در فروشگاه ثبت شده است.')
        ->and($preview['rows'][1]['errors'])->toContain('کد طرف‌حساب الزامی است.')
        ->and($preview['rows'][2]['errors'])->toContain('این کد در فایل تکراری است.')
        ->and($preview['rows'][3]['errors'])->toContain('این کد در فایل تکراری است.');
});

it('does not partially import a file with any invalid row', function () {
    $context = partyImportContext();
    $before = Party::query()->count();
    $file = partyImportCsv([
        [
            'code' => 'VALID-IMPORT',
            'name' => 'معتبر',
            'roles' => 'customer',
        ],
        [
            'code' => '',
            'name' => 'نامعتبر',
            'roles' => 'customer',
        ],
    ]);

    expect(fn () => app(PartyImportService::class)->import(
        $file,
        $context['store'],
        $context['manager'],
    ))->toThrow(DomainException::class)
        ->and(Party::query()->count())->toBe($before);
});

it('renders the import page and provides preview and commit endpoints', function () {
    $context = partyImportContext();
    $file = partyImportCsv([[
        'code' => 'HTTP-IMPORT',
        'name' => 'وارداتی HTTP',
        'roles' => 'customer',
    ]]);

    $this->actingAs($context['manager'])
        ->get(route('party-import.create'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('parties/Import')
            ->has('roleOptions'));

    $this->actingAs($context['manager'])
        ->post(route('party-import.preview'), ['file' => $file])
        ->assertOk()
        ->assertJsonPath('summary.valid', 1)
        ->assertJsonPath('summary.invalid', 0);

    $this->actingAs($context['manager'])
        ->post(route('party-import.store'), [
            'file' => partyImportCsv([[
                'code' => 'HTTP-IMPORT',
                'name' => 'وارداتی HTTP',
                'roles' => 'customer',
            ]]),
        ])
        ->assertRedirect(route('parties.index'))
        ->assertSessionHasNoErrors();

    expect(Party::query()->where('code', 'HTTP-IMPORT')->exists())->toBeTrue();
});

it('protects party import from cashiers', function () {
    $context = partyImportContext();
    $cashier = User::factory()->create();
    $cashier->forceFill(['role' => UserRole::Cashier])->save();

    $this->actingAs($cashier)
        ->get(route('party-import.create'))
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post(route('party-import.store'), [])
        ->assertForbidden();
});
