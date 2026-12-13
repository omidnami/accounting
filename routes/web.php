<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActiveBranchController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\BankReconciliationController;
use App\Http\Controllers\BranchManagementController;
use App\Http\Controllers\BranchSettingsController;
use App\Http\Controllers\CapitalTransactionController;
use App\Http\Controllers\CheckController;
use App\Http\Controllers\CustomerReceiptController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FinancialReportsController;
use App\Http\Controllers\FirstRunSetupController;
use App\Http\Controllers\FiscalYearController;
use App\Http\Controllers\GoodsInTransitReportController;
use App\Http\Controllers\InventoryAlertController;
use App\Http\Controllers\InventoryCardexController;
use App\Http\Controllers\InventoryProductLookupController;
use App\Http\Controllers\InventorySalesAnalyticsController;
use App\Http\Controllers\InventoryTransferController;
use App\Http\Controllers\InvoiceReturnController;
use App\Http\Controllers\InvoiceVoidController;
use App\Http\Controllers\ManualJournalController;
use App\Http\Controllers\OpeningBatchController;
use App\Http\Controllers\OpeningInventoryController;
use App\Http\Controllers\OperationalReportsController;
use App\Http\Controllers\PartyAdjustmentController;
use App\Http\Controllers\PartyController;
use App\Http\Controllers\PartyImportController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PrintJobController;
use App\Http\Controllers\ProductCategoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProductPriceUpdateController;
use App\Http\Controllers\ProductTrackingController;
use App\Http\Controllers\PurchaseInvoiceController;
use App\Http\Controllers\PurchaseLookupController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\ReturnRefundController;
use App\Http\Controllers\SalesInvoiceController;
use App\Http\Controllers\SalesLookupController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\SupplierPaymentController;
use App\Http\Controllers\TaxReportController;
use App\Http\Controllers\TreasuryAccountController;
use App\Http\Controllers\TreasuryAllocationController;
use App\Http\Controllers\TreasuryNettingController;
use App\Http\Controllers\TreasuryReversalController;
use App\Http\Controllers\TreasuryTransferController;
use App\Http\Controllers\TreasuryVoucherController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WarehouseController;
use App\Http\Middleware\EnsureFirstRunSetup;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');
Route::get('setup', [FirstRunSetupController::class, 'index'])
    ->middleware(EnsureFirstRunSetup::class)
    ->name('setup.index');
Route::post('setup', [FirstRunSetupController::class, 'store'])
    ->middleware(['throttle:6,1', EnsureFirstRunSetup::class])
    ->name('setup.store');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::middleware('module:pos')->group(function (): void {
        Route::get('pos', [PosController::class, 'index'])
            ->middleware('permission:pos.session.open')
            ->name('pos.index');
        Route::get('pos/products', [PosController::class, 'products'])
            ->middleware('permission:pos.session.open')
            ->name('pos.products');
        Route::get('pos/activity', [PosController::class, 'activity'])
            ->middleware('permission:pos.history.view')
            ->name('pos.activity');
        Route::get('pos/attempt', [PosController::class, 'attempt'])
            ->middleware('permission:pos.session.open')
            ->name('pos.attempt');
        Route::post('pos/sessions', [PosController::class, 'open'])
            ->middleware('permission:pos.session.open')
            ->name('pos.open');
        Route::post('pos/sessions/{session}/close', [PosController::class, 'close'])
            ->middleware('permission:pos.shift.close')
            ->name('pos.close');
        Route::post('pos/checkout', [PosController::class, 'checkout'])
            ->middleware('permission:pos.sale.checkout')
            ->name('pos.checkout');
        Route::post('pos/checks/{tender}/register', [PosController::class, 'resolve'])
            ->middleware('permission:pos.check.resolve')
            ->name('pos.checks.register');
    });

    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('reports', FinancialReportsController::class)->name('reports.index');
    Route::get('reports/operations', OperationalReportsController::class)
        ->name('reports.operations');
    Route::get('reports/reconciliation', ReconciliationController::class)
        ->name('reports.reconciliation');
    Route::get('reports/goods-in-transit', GoodsInTransitReportController::class)
        ->name('reports.goods-in-transit');
    Route::get('reports/tax', TaxReportController::class)->name('reports.tax');
    Route::get('reports/analytics', InventorySalesAnalyticsController::class)
        ->name('reports.analytics');
    Route::get('reports/export/financial', [ReportExportController::class, 'financial'])
        ->name('reports.export.financial');
    Route::get('reports/export/operations', [ReportExportController::class, 'operations'])
        ->name('reports.export.operations');
    Route::get('inventory/cardex/export', [ReportExportController::class, 'cardex'])
        ->name('inventory.cardex.export');
    Route::get('fiscal-years', [FiscalYearController::class, 'index'])
        ->name('fiscal-years.index');
    Route::post('fiscal-years', [FiscalYearController::class, 'store'])
        ->name('fiscal-years.store');
    Route::patch('fiscal-years/{fiscalYear}/current', [FiscalYearController::class, 'setCurrent'])
        ->name('fiscal-years.current');
    Route::patch('fiscal-years/periods/{accountingPeriod}/close', [
        FiscalYearController::class,
        'closePeriod',
    ])->name('fiscal-years.periods.close');
    Route::patch('fiscal-years/periods/{accountingPeriod}/reopen', [
        FiscalYearController::class,
        'reopenPeriod',
    ])->name('fiscal-years.periods.reopen');
    Route::patch('fiscal-years/{fiscalYear}/close', [
        FiscalYearController::class,
        'closeYear',
    ])->name('fiscal-years.close');
    Route::patch('fiscal-years/{fiscalYear}/reopen', [
        FiscalYearController::class,
        'reopenYear',
    ])->name('fiscal-years.reopen');
    Route::get('journals', [ManualJournalController::class, 'index'])
        ->name('journals.index');
    Route::get('journals/create', [ManualJournalController::class, 'create'])
        ->name('journals.create');
    Route::post('journals', [ManualJournalController::class, 'store'])
        ->name('journals.store');
    Route::get('journals/{journalEntry}', [ManualJournalController::class, 'show'])
        ->name('journals.show');
    Route::get('journals/{journalEntry}/edit', [ManualJournalController::class, 'edit'])
        ->name('journals.edit');
    Route::put('journals/{journalEntry}', [ManualJournalController::class, 'update'])
        ->name('journals.update');
    Route::post('journals/{journalEntry}/post', [ManualJournalController::class, 'post'])
        ->name('journals.post');
    Route::delete('journals/{journalEntry}', [ManualJournalController::class, 'destroy'])
        ->name('journals.destroy');
    Route::get('inventory/cardex', InventoryCardexController::class)->name('inventory.cardex');
    Route::get('inventory/lookups/products', InventoryProductLookupController::class)
        ->name('inventory.lookups.products');
    Route::post('inventory/counts/import', [StockCountController::class, 'import'])
        ->name('stock-counts.import');
    Route::post('inventory/alerts/{alert}/acknowledge', [
        InventoryAlertController::class,
        'acknowledge',
    ])->name('inventory-alerts.acknowledge');
    Route::resource('inventory/counts', StockCountController::class)
        ->parameters(['counts' => 'stockCount'])
        ->names('stock-counts')
        ->except('destroy');
    Route::post('inventory/counts/{stockCount}/post', [
        StockCountController::class,
        'post',
    ])->name('stock-counts.post');
    Route::delete('inventory/counts/{stockCount}', [
        StockCountController::class,
        'destroy',
    ])->name('stock-counts.destroy');
    Route::get('inventory/transfers', [InventoryTransferController::class, 'index'])
        ->name('inventory-transfers.index');
    Route::get('inventory/transfers/create', [InventoryTransferController::class, 'create'])
        ->name('inventory-transfers.create');
    Route::post('inventory/transfers', [InventoryTransferController::class, 'store'])
        ->name('inventory-transfers.store');
    Route::get('inventory/transfers/{transfer}', [InventoryTransferController::class, 'show'])
        ->name('inventory-transfers.show');
    Route::post('inventory/transfers/{transfer}/receive', [InventoryTransferController::class, 'receive'])
        ->name('inventory-transfers.receive');
    Route::post('inventory/transfers/{transfer}/discrepancy', [InventoryTransferController::class, 'recordDiscrepancy'])
        ->name('inventory-transfers.discrepancy');
    Route::post('inventory/transfers/{transfer}/reversal', [InventoryTransferController::class, 'requestReversal'])
        ->name('inventory-transfers.reversal');
    Route::patch('active-branch', [ActiveBranchController::class, 'update'])
        ->name('branches.switch');
    Route::resource('warehouses', WarehouseController::class)
        ->except(['show']);
    Route::patch('warehouses/{warehouse}/status', [WarehouseController::class, 'status'])
        ->name('warehouses.status');

    Route::resource('branches', BranchManagementController::class)
        ->except(['show']);
    Route::patch('branches/{branch}/default', [
        BranchManagementController::class,
        'setDefault',
    ])->name('branches.default');
    Route::patch('branches/{branch}/status', [
        BranchManagementController::class,
        'updateStatus',
    ])->name('branches.status');
    Route::post('branches/{branch}/zero-opening', [
        BranchManagementController::class,
        'declareZeroOpening',
    ])->name('branches.zero-opening');
    Route::get('branches/{branch}/settings', [
        BranchSettingsController::class,
        'edit',
    ])->name('branches.settings.edit');
    Route::patch('branches/{branch}/settings', [
        BranchSettingsController::class,
        'update',
    ])->name('branches.settings.update');
    Route::get('audit-logs/export', [AuditLogController::class, 'export'])
        ->name('audit-logs.export');
    Route::get('audit-logs', AuditLogController::class)->name('audit-logs.index');
    Route::get('returns/{invoice}/refund', [ReturnRefundController::class, 'create'])
        ->name('returns.refund.create');
    Route::post('returns/{invoice}/refund', [ReturnRefundController::class, 'store'])
        ->name('returns.refund.store');
    Route::resource('accounts', AccountController::class)
        ->parameters(['account' => 'account'])
        ->except(['show', 'destroy']);
    Route::get('inventory-openings', [OpeningInventoryController::class, 'index'])
        ->name('inventory-openings.index');
    Route::get('opening-batches', [OpeningBatchController::class, 'index'])
        ->name('opening-batches.index');
    Route::post('opening-batches', [OpeningBatchController::class, 'store'])
        ->name('opening-batches.store');
    Route::post('opening-batches/{openingBatch}/reverse', [OpeningBatchController::class, 'reverse'])
        ->name('opening-batches.reverse');
    Route::post('inventory-openings', [OpeningInventoryController::class, 'store'])
        ->name('inventory-openings.store');
    Route::resource('users', UserManagementController::class)
        ->except(['show', 'destroy']);
    Route::get('treasury/bank-reconciliation', [BankReconciliationController::class, 'index'])
        ->name('bank-reconciliation.index');
    Route::post('treasury/bank-reconciliation/import', [BankReconciliationController::class, 'import'])
        ->name('bank-reconciliation.import');
    Route::post('treasury/bank-reconciliation/imports/{bankStatementImport}/auto-match', [
        BankReconciliationController::class,
        'autoMatch',
    ])->name('bank-reconciliation.auto-match');
    Route::post('treasury/bank-reconciliation/match', [BankReconciliationController::class, 'match'])
        ->name('bank-reconciliation.match');

    Route::get('treasury/reversals', [TreasuryReversalController::class, 'index'])
        ->name('treasury-reversals.index');
    Route::post('treasury/reversals', [TreasuryReversalController::class, 'store'])
        ->name('treasury-reversals.store');

    Route::get('treasury/capital', [CapitalTransactionController::class, 'index'])
        ->name('capital-transactions.index');
    Route::post('treasury/capital', [CapitalTransactionController::class, 'store'])
        ->name('capital-transactions.store');

    Route::get('treasury/vouchers', [TreasuryVoucherController::class, 'index'])
        ->name('treasury-vouchers.index');
    Route::post('treasury/vouchers', [TreasuryVoucherController::class, 'store'])
        ->name('treasury-vouchers.store');

    Route::get('treasury/transfers', [TreasuryTransferController::class, 'index'])
        ->name('treasury-transfers.index');
    Route::post('treasury/transfers', [TreasuryTransferController::class, 'store'])
        ->name('treasury-transfers.store');

    Route::get('treasury/nettings/options', [TreasuryNettingController::class, 'options'])
        ->name('treasury-nettings.options');
    Route::get('treasury/nettings', [TreasuryNettingController::class, 'index'])
        ->name('treasury-nettings.index');
    Route::post('treasury/nettings', [TreasuryNettingController::class, 'store'])
        ->name('treasury-nettings.store');

    Route::get('treasury/allocations/options', [TreasuryAllocationController::class, 'options'])
        ->name('treasury-allocations.options');
    Route::get('treasury/allocations', [TreasuryAllocationController::class, 'index'])
        ->name('treasury-allocations.index');
    Route::post('treasury/allocations', [TreasuryAllocationController::class, 'store'])
        ->name('treasury-allocations.store');

    Route::resource('treasury-accounts', TreasuryAccountController::class)
        ->parameters(['treasury-accounts' => 'treasuryAccount'])
        ->except(['show', 'destroy']);
    Route::patch('treasury-accounts/{treasuryAccount}/status', [
        TreasuryAccountController::class,
        'status',
    ])->name('treasury-accounts.status');
    Route::get('parties/adjustments', [PartyAdjustmentController::class, 'index'])
        ->name('party-adjustments.index');
    Route::post('parties/adjustments', [PartyAdjustmentController::class, 'store'])
        ->name('party-adjustments.store');
    Route::post('parties/adjustments/{partyAdjustment}/reverse', [
        PartyAdjustmentController::class,
        'reverse',
    ])->name('party-adjustments.reverse');

    Route::get('parties/import', [PartyImportController::class, 'create'])
        ->name('party-import.create');
    Route::post('parties/import/preview', [PartyImportController::class, 'preview'])
        ->name('party-import.preview');
    Route::post('parties/import', [PartyImportController::class, 'store'])
        ->name('party-import.store');

    Route::resource('parties', PartyController::class)
        ->except(['show', 'destroy']);
    Route::get('products/price-update', [ProductPriceUpdateController::class, 'create'])
        ->name('product-price-import.create');
    Route::post('products/price-update/preview', [ProductPriceUpdateController::class, 'preview'])
        ->name('product-price-import.preview');
    Route::post('products/price-update', [ProductPriceUpdateController::class, 'store'])
        ->name('product-price-import.store');

    Route::get('products/import', [ProductImportController::class, 'create'])
        ->name('product-import.create');
    Route::post('products/import/preview', [ProductImportController::class, 'preview'])
        ->name('product-import.preview');
    Route::post('products/import', [ProductImportController::class, 'store'])
        ->name('product-import.store');

    Route::resource('products', ProductController::class)
        ->except(['show', 'destroy']);
    Route::get('products/{product}/image', [ProductController::class, 'image'])
        ->name('products.image');
    Route::resource('product-categories', ProductCategoryController::class)
        ->only(['index', 'store', 'update']);
    Route::get('products/{product}/tracking', [ProductTrackingController::class, 'index'])
        ->name('products.tracking');
    Route::post('products/{product}/tracking/batches', [ProductTrackingController::class, 'storeBatch'])
        ->name('products.tracking.batches.store');
    Route::post('products/{product}/tracking/serials', [ProductTrackingController::class, 'storeSerials'])
        ->name('products.tracking.serials.store');
    Route::patch('products/{product}/tracking/serials/{serial}/void', [
        ProductTrackingController::class,
        'voidSerial',
    ])->name('products.tracking.serials.void');
    Route::get('sales/lookups/customers', [SalesLookupController::class, 'customers'])
        ->name('sales.lookups.customers');
    Route::get('sales/lookups/products', [SalesLookupController::class, 'products'])
        ->name('sales.lookups.products');
    Route::get('receipts/lookups/customers', [CustomerReceiptController::class, 'customers'])
        ->name('receipts.lookups.customers');
    Route::get('receipts/lookups/invoices', [CustomerReceiptController::class, 'openInvoices'])
        ->name('receipts.lookups.invoices');
    Route::get('receipts', [CustomerReceiptController::class, 'index'])->name('receipts.index');
    Route::get('receipts/create', [CustomerReceiptController::class, 'create'])->name('receipts.create');
    Route::post('receipts', [CustomerReceiptController::class, 'store'])->name('receipts.store');
    Route::get('receipts/{receipt}', [CustomerReceiptController::class, 'show'])->name('receipts.show');
    Route::get('checks', [CheckController::class, 'index'])->name('checks.index');
    Route::get('checks/create', [CheckController::class, 'create'])->name('checks.create');
    Route::get('checks/{check}/edit', [CheckController::class, 'edit'])->name('checks.edit');
    Route::patch('checks/{check}', [CheckController::class, 'update'])->name('checks.update');
    Route::post('checks', [CheckController::class, 'store'])->name('checks.store');
    Route::get('checks/{check}', [CheckController::class, 'show'])->name('checks.show');
    Route::post('checks/{check}/cancel', [CheckController::class, 'cancel'])->name('checks.cancel');
    Route::post('checks/{check}/settle', [CheckController::class, 'settle'])->name('checks.settle');
    Route::post('checks/{check}/bounce', [CheckController::class, 'bounce'])->name('checks.bounce');
    Route::get('purchases/lookups/suppliers', [PurchaseLookupController::class, 'suppliers'])
        ->name('purchases.lookups.suppliers');
    Route::get('purchases/lookups/products', [PurchaseLookupController::class, 'products'])
        ->name('purchases.lookups.products');
    Route::get('purchases', [PurchaseInvoiceController::class, 'index'])->name('purchases.index');
    Route::post('invoices/{invoice}/void', [InvoiceVoidController::class, 'store'])
        ->name('invoices.void');

    Route::get('purchases/create', [PurchaseInvoiceController::class, 'create'])->name('purchases.create');
    Route::post('purchases', [PurchaseInvoiceController::class, 'store'])->name('purchases.store');
    Route::get('purchases/{invoice}/edit', [PurchaseInvoiceController::class, 'edit'])
        ->name('purchases.edit');
    Route::put('purchases/{invoice}', [PurchaseInvoiceController::class, 'update'])
        ->name('purchases.update');
    Route::get('purchases/{invoice}', [PurchaseInvoiceController::class, 'show'])->name('purchases.show');
    Route::post('purchases/{invoice}/confirm', [PurchaseInvoiceController::class, 'confirm'])
        ->name('purchases.confirm');
    Route::delete('purchases/{invoice}', [PurchaseInvoiceController::class, 'destroy'])
        ->name('purchases.destroy');
    Route::get('payments/lookups/suppliers', [SupplierPaymentController::class, 'suppliers'])
        ->name('payments.lookups.suppliers');
    Route::get('payments/lookups/invoices', [SupplierPaymentController::class, 'openInvoices'])
        ->name('payments.lookups.invoices');
    Route::get('payments', [SupplierPaymentController::class, 'index'])->name('payments.index');
    Route::get('payments/create', [SupplierPaymentController::class, 'create'])->name('payments.create');
    Route::post('payments', [SupplierPaymentController::class, 'store'])->name('payments.store');
    Route::get('payments/{payment}', [SupplierPaymentController::class, 'show'])->name('payments.show');
    Route::get('quotations', [QuotationController::class, 'index'])->name('quotations.index');
    Route::get('quotations/create', [QuotationController::class, 'create'])->name('quotations.create');
    Route::post('quotations', [QuotationController::class, 'store'])->name('quotations.store');
    Route::get('quotations/{quotation}/edit', [QuotationController::class, 'edit'])
        ->name('quotations.edit');
    Route::put('quotations/{quotation}', [QuotationController::class, 'update'])
        ->name('quotations.update');
    Route::get('quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
    Route::post('quotations/{quotation}/convert', [QuotationController::class, 'convert'])
        ->name('quotations.convert');
    Route::post('quotations/{quotation}/cancel', [QuotationController::class, 'cancel'])
        ->name('quotations.cancel');
    Route::delete('quotations/{quotation}', [QuotationController::class, 'destroy'])
        ->name('quotations.destroy');

    Route::get('sales', [SalesInvoiceController::class, 'index'])->name('sales.index');
    Route::get('sales/create', [SalesInvoiceController::class, 'create'])->name('sales.create');
    Route::post('sales', [SalesInvoiceController::class, 'store'])->name('sales.store');
    Route::get('sales/{invoice}/edit', [SalesInvoiceController::class, 'edit'])
        ->name('sales.edit');
    Route::put('sales/{invoice}', [SalesInvoiceController::class, 'update'])
        ->name('sales.update');
    Route::get('sales/{invoice}', [SalesInvoiceController::class, 'show'])->name('sales.show');
    Route::post('sales/{invoice}/confirm', [SalesInvoiceController::class, 'confirm'])
        ->name('sales.confirm');
    Route::post('sales/{invoice}/print-agent', [PrintJobController::class, 'queueSales'])
        ->name('sales.print-agent');
    Route::delete('sales/{invoice}', [SalesInvoiceController::class, 'destroy'])
        ->name('sales.destroy');
    Route::get('sales/{invoice}/return', [InvoiceReturnController::class, 'createSales'])
        ->name('sales.returns.create');
    Route::post('sales/{invoice}/return', [InvoiceReturnController::class, 'storeSales'])
        ->name('sales.returns.store');
    Route::get('sales/returns/{return}', [InvoiceReturnController::class, 'showSales'])
        ->name('sales.returns.show');
    Route::get('sales/returns/{return}/edit', [InvoiceReturnController::class, 'editSales'])
        ->name('sales.returns.edit');
    Route::put('sales/returns/{return}', [InvoiceReturnController::class, 'updateSales'])
        ->name('sales.returns.update');
    Route::post('sales/returns/{return}/confirm', [InvoiceReturnController::class, 'confirmSales'])
        ->name('sales.returns.confirm');
    Route::delete('sales/returns/{return}', [InvoiceReturnController::class, 'destroySales'])
        ->name('sales.returns.destroy');
    Route::get('purchases/{invoice}/return', [InvoiceReturnController::class, 'createPurchase'])
        ->name('purchases.returns.create');
    Route::post('purchases/{invoice}/return', [InvoiceReturnController::class, 'storePurchase'])
        ->name('purchases.returns.store');
    Route::get('purchases/returns/{return}', [InvoiceReturnController::class, 'showPurchase'])
        ->name('purchases.returns.show');
    Route::get('purchases/returns/{return}/edit', [InvoiceReturnController::class, 'editPurchase'])
        ->name('purchases.returns.edit');
    Route::put('purchases/returns/{return}', [InvoiceReturnController::class, 'updatePurchase'])
        ->name('purchases.returns.update');
    Route::post('purchases/returns/{return}/confirm', [InvoiceReturnController::class, 'confirmPurchase'])
        ->name('purchases.returns.confirm');
    Route::delete('purchases/returns/{return}', [InvoiceReturnController::class, 'destroyPurchase'])
        ->name('purchases.returns.destroy');
});

require __DIR__.'/settings.php';
