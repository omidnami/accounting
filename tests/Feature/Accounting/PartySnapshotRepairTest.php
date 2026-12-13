<?php

use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Store;
use App\Models\Supplier;
use App\Services\Reporting\MigrationPreflightService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Database\Seeders\StoreSeeder;
use Illuminate\Support\Facades\DB;

it('reports and repairs a missing party snapshot with legacy provenance', function () {
    app(StoreSeeder::class)->run();
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();
    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = Branch::query()->where('store_id', $store->id)->where('is_default', true)->firstOrFail();
    $fiscalYear = FiscalYear::query()->where('store_id', $store->id)->where('is_current', true)->firstOrFail();
    $party = Party::query()->create([
        'store_id' => $store->id,
        'code' => 'REPAIR-SUPPLIER',
        'name' => 'تأمین‌کننده تعمیر Snapshot',
        'is_active' => true,
    ]);
    $supplier = Supplier::query()->create([
        'party_id' => $party->id,
        'is_active' => true,
    ]);
    $invoiceId = DB::table('invoices')->insertGetId([
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_number' => 'PI-REPAIR-1',
        'invoice_date' => $fiscalYear->starts_on->toDateString(),
        'type' => 'purchase',
        'status' => 'confirmed',
        'supplier_id' => $supplier->id,
        'subtotal' => 100,
        'total' => 100,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $report = app(MigrationPreflightService::class)->report(
        $store,
        $fiscalYear->starts_on->toDateString(),
    );
    $issue = collect($report['issues'])->firstWhere('reference', 'PI-REPAIR-1');

    expect($issue)->not->toBeNull()
        ->and($issue['code'])->toBe('missing_party_snapshot')
        ->and($issue['entity_id'])->toBe($invoiceId)
        ->and($issue['resolution'])->toContain('accounting:repair:party-snapshots');

    $this->artisan('accounting:repair:party-snapshots', ['--apply' => true])
        ->assertExitCode(0);

    $snapshot = json_decode(
        (string) DB::table('invoices')->where('id', $invoiceId)->value('party_snapshot'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($snapshot['party_id'])->toBe($party->id)
        ->and($snapshot['legacy_current'])->toBeTrue()
        ->and(DB::table('audit_logs')
            ->where('event', 'party_snapshot_backfilled')
            ->where('auditable_type', Invoice::class)
            ->where('auditable_id', $invoiceId)
            ->exists())->toBeTrue();
});
