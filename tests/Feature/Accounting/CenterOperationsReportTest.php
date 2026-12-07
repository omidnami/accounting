<?php

use App\Models\DimensionType;
use App\Models\DimensionValue;
use App\Models\Store;
use App\Services\Reporting\CenterOperationsReportService;
use Database\Seeders\AccountingSetupSeeder;
use Database\Seeders\AccountSeeder;
use Illuminate\Support\Facades\DB;

it('summarizes sales and purchases by their center', function () {
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $fiscalYear = $store->fiscalYears()->where('is_current', true)->firstOrFail();
    $profitType = DimensionType::query()->where('code', 'profit_center')->firstOrFail();
    $costType = DimensionType::query()->where('code', 'cost_center')->firstOrFail();
    $profit = DimensionValue::query()->create([
        'dimension_type_id' => $profitType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'OPS-PROFIT',
        'name' => 'مرکز سود عملیاتی',
        'is_active' => true,
        'version' => 1,
    ]);
    $cost = DimensionValue::query()->create([
        'dimension_type_id' => $costType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'OPS-COST',
        'name' => 'مرکز هزینه عملیاتی',
        'is_active' => true,
        'version' => 1,
    ]);

    foreach ([
        ['OPS-S-1', 'sales', '2026-04-01', '100.00', $profit->id, null],
        ['OPS-S-2', 'sales', '2026-04-02', '200.00', $profit->id, null],
        ['OPS-S-3', 'sales', '2026-04-03', '50.00', null, null],
        ['OPS-SR-1', 'sales_return', '2026-04-05', '50.00', $profit->id, null],
        ['OPS-P-1', 'purchase', '2026-04-04', '300.00', null, $cost->id],
    ] as [$number, $type, $date, $total, $profitId, $costId]) {
        DB::table('invoices')->insert([
            'invoice_number' => $number,
            'type' => $type,
            'invoice_date' => $date,
            'status' => 'confirmed',
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'subtotal' => $total,
            'discount_total' => '0.00',
            'tax_total' => '0.00',
            'total' => $total,
            'profit_center_dimension_value_id' => $profitId,
            'cost_center_dimension_value_id' => $costId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $report = app(CenterOperationsReportService::class)->report(
        $store,
        '2026-04-01',
        '2026-04-30',
        $branch->id,
    );

    expect($report['sales']['rows'])->toHaveCount(1)
        ->and($report['sales']['rows'][0]['code'])->toBe('OPS-PROFIT')
        ->and($report['sales']['rows'][0]['invoice_count'])->toBe(2)
        ->and($report['sales']['rows'][0]['total'])->toBe('250.00')
        ->and($report['sales']['unassigned']['invoice_count'])->toBe(1)
        ->and($report['sales']['totals']['total'])->toBe('300.00')
        ->and($report['purchases']['rows'][0]['code'])->toBe('OPS-COST')
        ->and($report['purchases']['totals']['total'])->toBe('300.00');
});

it('keeps the center snapshot after renaming the dimension value', function () {
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $fiscalYear = $store->fiscalYears()->where('is_current', true)->firstOrFail();
    $profitType = DimensionType::query()->where('code', 'profit_center')->firstOrFail();
    $profit = DimensionValue::query()->create([
        'dimension_type_id' => $profitType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'OLD-PROFIT',
        'name' => 'نام قدیمی',
        'is_active' => true,
        'version' => 1,
    ]);

    DB::table('invoices')->insert([
        'invoice_number' => 'OPS-SNAPSHOT',
        'type' => 'sales',
        'invoice_date' => '2026-04-01',
        'status' => 'confirmed',
        'store_id' => $store->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'subtotal' => '100.00',
        'discount_total' => '0.00',
        'tax_total' => '0.00',
        'total' => '100.00',
        'profit_center_dimension_value_id' => $profit->id,
        'profit_center_code_snapshot' => 'OLD-PROFIT',
        'profit_center_name_snapshot' => 'نام قدیمی',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $profit->forceFill(['code' => 'NEW-PROFIT', 'name' => 'نام جدید'])->save();

    $report = app(CenterOperationsReportService::class)->report(
        $store,
        '2026-04-01',
        '2026-04-30',
        $branch->id,
    );

    expect($report['sales']['rows'][0]['code'])->toBe('OLD-PROFIT')
        ->and($report['sales']['rows'][0]['name'])->toBe('نام قدیمی');
});

it('nets a fully returned invoice to zero center total', function () {
    app(AccountSeeder::class)->run();
    app(AccountingSetupSeeder::class)->run();

    $store = Store::query()->where('code', 'MAIN')->firstOrFail();
    $branch = $store->defaultBranch()->firstOrFail();
    $fiscalYear = $store->fiscalYears()->where('is_current', true)->firstOrFail();
    $profitType = DimensionType::query()->where('code', 'profit_center')->firstOrFail();
    $profit = DimensionValue::query()->create([
        'dimension_type_id' => $profitType->id,
        'store_id' => $store->id,
        'branch_scope_id' => 0,
        'source_kind' => 'custom',
        'code' => 'FULL-RETURN',
        'name' => 'مرکز برگشت کامل',
        'is_active' => true,
        'version' => 1,
    ]);

    foreach ([
        ['CENTER-FULL-SALE', 'sales', 'reversed'],
        ['CENTER-FULL-RETURN', 'sales_return', 'confirmed'],
    ] as [$number, $type, $status]) {
        DB::table('invoices')->insert([
            'invoice_number' => $number,
            'type' => $type,
            'invoice_date' => '2026-04-01',
            'status' => $status,
            'store_id' => $store->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'subtotal' => '100.00',
            'discount_total' => '0.00',
            'tax_total' => '0.00',
            'total' => '100.00',
            'profit_center_dimension_value_id' => $profit->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $report = app(CenterOperationsReportService::class)->report(
        $store,
        '2026-04-01',
        '2026-04-30',
        $branch->id,
    );

    expect($report['sales']['rows'][0]['total'])->toBe('0.00')
        ->and($report['sales']['totals']['total'])->toBe('0.00');
});
