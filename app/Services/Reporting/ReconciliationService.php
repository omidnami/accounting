<?php

namespace App\Services\Reporting;

use App\Enums\InvoiceType;
use App\Enums\JournalEntryStatus;
use App\Enums\ValuationMethod;
use App\Models\Branch;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Models\Store;
use App\Services\Accounting\SettingService;
use App\Services\Inventory\OpeningInventoryService;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class ReconciliationService
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly OpeningInventoryService $openingInventory,
        private readonly AgingReportService $aging,
        private readonly TaxReportService $tax,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function report(Store $store, string $asOf): array
    {
        $asOf = $asOf === '' ? now()->toDateString() : $asOf;
        $checks = [
            $this->glBalanceCheck($store, $asOf),
            $this->unbalancedEntriesCheck($store, $asOf),
            $this->inventoryReconciliationCheck($store, $asOf),
            $this->layerParityCheck($store),
            $this->goodsInTransitCheck($store, $asOf),
            $this->agingReconciliationCheck($store, $asOf, InvoiceType::Sales),
            $this->agingReconciliationCheck($store, $asOf, InvoiceType::Purchase),
            $this->taxReconciliationCheck($store, $asOf),
            $this->accountMappingCheck($store),
            $this->treasuryPolicyCheck($store, $asOf),
            $this->bankReconciliationCheck($store, $asOf),
            $this->openPosSessionsCheck($store),
        ];
        $summary = ['ok' => 0, 'warning' => 0, 'failed' => 0];

        foreach ($checks as $check) {
            $summary[$check['status']]++;
        }

        return [
            'as_of' => $asOf,
            'checks' => $checks,
            'summary' => [
                ...$summary,
                'healthy' => $summary['failed'] === 0,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function glBalanceCheck(Store $store, string $asOf): array
    {
        $totals = DB::table('journal_entry_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->where('entries.store_id', $store->id)
            ->where('entries.status', JournalEntryStatus::Posted->value)
            ->whereDate('entries.entry_date', '<=', $asOf)
            ->selectRaw('COALESCE(SUM(lines.debit), 0) AS debit_total, COALESCE(SUM(lines.credit), 0) AS credit_total')
            ->first();
        $debit = Decimal::normalize((string) ($totals->debit_total ?? 0), 2);
        $credit = Decimal::normalize((string) ($totals->credit_total ?? 0), 2);
        $difference = Decimal::subtract($debit, $credit, 2);

        return $this->check(
            'gl_balance',
            'تراز دفتر کل',
            $difference,
            $debit,
            $credit,
            Decimal::compare($difference, '0', 2) === 0 ? 'ok' : 'failed',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function unbalancedEntriesCheck(Store $store, string $asOf): array
    {
        $rows = DB::table('journal_entries as entries')
            ->join('journal_entry_lines as lines', 'lines.journal_entry_id', '=', 'entries.id')
            ->where('entries.store_id', $store->id)
            ->where('entries.status', JournalEntryStatus::Posted->value)
            ->whereDate('entries.entry_date', '<=', $asOf)
            ->groupBy('entries.id')
            ->havingRaw('ABS(SUM(lines.debit - lines.credit)) > 0.009')
            ->selectRaw('entries.id')
            ->get();

        return $this->check(
            'unbalanced_entries',
            'اسناد ناتراز',
            (string) $rows->count(),
            '0',
            (string) $rows->count(),
            $rows->isEmpty() ? 'ok' : 'failed',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function inventoryReconciliationCheck(Store $store, string $asOf): array
    {
        $gl = '0.00';
        $subledger = '0.00';
        $difference = '0.00';
        $branches = $store->branches()->orderBy('id')->get();
        $details = [];

        foreach ($branches as $branch) {
            $reconciliation = $this->openingInventory->reconciliation($store->id, $branch->id, $asOf);
            $gl = Decimal::add($gl, $reconciliation['gl'], 2);
            $subledger = Decimal::add($subledger, $reconciliation['subledger'], 2);
            $difference = Decimal::add($difference, $reconciliation['difference'], 2);

            if (Decimal::compare($reconciliation['difference'], '0', 2) !== 0) {
                $details[] = [
                    'branch' => $branch->name,
                    'gl' => $reconciliation['gl'],
                    'subledger' => $reconciliation['subledger'],
                    'difference' => $reconciliation['difference'],
                ];
            }
        }

        return $this->check(
            'inventory_gl',
            'تطبیق موجودی و دفتر کل',
            $difference,
            $gl,
            $subledger,
            Decimal::compare($difference, '0', 2) === 0 ? 'ok' : 'failed',
            $details,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function layerParityCheck(Store $store): array
    {
        $branchIds = Branch::query()
            ->where('store_id', $store->id)
            ->where('valuation_method', ValuationMethod::Fifo->value)
            ->pluck('id')
            ->all();
        $balances = collect();

        if ($branchIds !== []) {
            $balances = DB::table('inventory_balances')
                ->where('store_id', $store->id)
                ->whereIn('branch_id', $branchIds)
                ->selectRaw('warehouse_id, product_id, SUM(inventory_value) AS balance_value')
                ->groupBy('warehouse_id', 'product_id')
                ->get()
                ->keyBy(fn ($row): string => $row->warehouse_id.':'.$row->product_id);
        }

        $layers = DB::table('inventory_cost_layers')
            ->where('store_id', $store->id)
            ->when($branchIds !== [], fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($branchIds === [], fn ($query) => $query->whereRaw('1 = 0'))
            ->selectRaw('warehouse_id, product_id, SUM(value_remaining) AS layer_value')
            ->groupBy('warehouse_id', 'product_id')
            ->get()
            ->keyBy(fn ($row): string => $row->warehouse_id.':'.$row->product_id);
        $keys = collect($balances->keys())->merge($layers->keys())->unique();
        $balanceTotal = '0.00';
        $layerTotal = '0.00';
        $difference = '0.00';
        $details = [];

        foreach ($keys as $key) {
            $balanceRow = $balances->get((string) $key);
            $layerRow = $layers->get((string) $key);
            $balance = Decimal::normalize(
                $balanceRow === null ? '0' : (string) $balanceRow->balance_value,
                2,
            );
            $layer = Decimal::normalize(
                $layerRow === null ? '0' : (string) $layerRow->layer_value,
                2,
            );
            $rowDifference = Decimal::subtract($balance, $layer, 2);
            $balanceTotal = Decimal::add($balanceTotal, $balance, 2);
            $layerTotal = Decimal::add($layerTotal, $layer, 2);
            $difference = Decimal::add($difference, $rowDifference, 2);

            if (Decimal::compare($rowDifference, '0', 2) !== 0) {
                $details[] = [
                    'warehouse_product' => $key,
                    'balance' => $balance,
                    'layers' => $layer,
                    'difference' => $rowDifference,
                ];
            }
        }

        return $this->check(
            'layer_parity',
            'هم‌خوانی لایه‌های بهای تمام‌شده',
            $difference,
            $balanceTotal,
            $layerTotal,
            Decimal::compare($difference, '0', 2) === 0 ? 'ok' : 'failed',
            $details,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function goodsInTransitCheck(Store $store, string $asOf): array
    {
        $accountId = $this->settings->defaultAccountId('goods_in_transit', $store->id);
        $gl = Decimal::normalize((string) JournalEntryLine::query()
            ->where('account_id', $accountId)
            ->whereHas('journalEntry', fn ($query) => $query
                ->posted()
                ->where('store_id', $store->id)
                ->whereDate('entry_date', '<=', $asOf))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')
            ->value('net'), 2);
        $remaining = Decimal::normalize((string) DB::table('inventory_transfers as transfers')
            ->join('inventory_transfer_items as items', 'items.inventory_transfer_id', '=', 'transfers.id')
            ->where('transfers.store_id', $store->id)
            ->whereIn('transfers.status', ['in_transit', 'partially_received'])
            ->selectRaw('COALESCE(SUM(items.total_cost - items.received_total_cost - items.discrepancy_total_cost), 0) AS remaining')
            ->value('remaining'), 2);
        $difference = Decimal::subtract($gl, $remaining, 2);

        return $this->check(
            'goods_in_transit',
            'تطبیق کالای در راه ۱۱۰۹',
            $difference,
            $gl,
            $remaining,
            Decimal::compare($difference, '0', 2) === 0 ? 'ok' : 'failed',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function agingReconciliationCheck(Store $store, string $asOf, InvoiceType $type): array
    {
        $isReceivable = $type === InvoiceType::Sales;
        $accountCode = $isReceivable ? '1103' : '2101';
        $accountId = $this->accountId($store, $accountCode);
        $gl = Decimal::normalize((string) JournalEntryLine::query()
            ->where('account_id', $accountId)
            ->whereHas('journalEntry', fn ($query) => $query
                ->posted()
                ->where('store_id', $store->id)
                ->whereDate('entry_date', '<=', $asOf))
            ->selectRaw(
                $isReceivable
                    ? 'COALESCE(SUM(debit - credit), 0) AS net'
                    : 'COALESCE(SUM(credit - debit), 0) AS net',
            )
            ->value('net'), 2);
        $aging = $this->aging->summary($store->id, $type, $asOf, null)['total'];
        $difference = Decimal::subtract($gl, $aging, 2);

        return $this->check(
            $isReceivable ? 'receivables_aging' : 'payables_aging',
            $isReceivable ? 'تطبیق حساب‌های دریافتنی' : 'تطبیق حساب‌های پرداختنی',
            $difference,
            $gl,
            $aging,
            Decimal::compare($difference, '0', 2) === 0 ? 'ok' : 'warning',
            [[
                'note' => 'اختلاف می‌تواند شامل ماندهٔ اولیه، سند دستی یا تعدیل طرف‌حساب باشد.',
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function taxReconciliationCheck(Store $store, string $asOf): array
    {
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $store->id)
            ->where('is_current', true)
            ->first();

        if ($fiscalYear === null) {
            return $this->check('vat', 'تطبیق مالیات بر ارزش افزوده', '0.00', '0.00', '0.00', 'warning', [
                ['note' => 'سال مالی جاری پیدا نشد.'],
            ]);
        }

        $from = $fiscalYear->starts_on->toDateString();
        $report = $this->tax->report($store->id, $from, $asOf, null);
        $outputTax = (string) $report['summary']['output_tax'];
        $inputTax = (string) $report['summary']['input_tax'];
        $outputGl = $this->glNet($store, $this->accountId($store, '2102'), $asOf, creditSide: true);
        $inputGl = $this->glNet($store, $this->accountId($store, '1106'), $asOf);
        $outputDifference = Decimal::subtract($outputTax, $outputGl, 2);
        $inputDifference = Decimal::subtract($inputTax, $inputGl, 2);
        $difference = Decimal::add(
            $this->absolute($outputDifference),
            $this->absolute($inputDifference),
            2,
        );

        return $this->check(
            'vat',
            'تطبیق مالیات بر ارزش افزوده',
            $difference,
            Decimal::add($outputTax, $inputTax, 2),
            Decimal::add($outputGl, $inputGl, 2),
            Decimal::compare($difference, '0', 2) === 0 ? 'ok' : 'warning',
            [
                ['note' => 'خروجی', 'report' => $outputTax, 'gl' => $outputGl, 'difference' => $outputDifference],
                ['note' => 'ورودی', 'report' => $inputTax, 'gl' => $inputGl, 'difference' => $inputDifference],
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function accountMappingCheck(Store $store): array
    {
        $errors = [];

        foreach (array_keys((array) config('accounting.default_accounts', [])) as $key) {
            try {
                $this->settings->defaultAccountId((string) $key, $store->id);
            } catch (\Throwable $exception) {
                $errors[] = ['mapping' => $key, 'error' => $exception->getMessage()];
            }
        }

        return $this->check(
            'account_mappings',
            'نگاشت حساب‌های پیش‌فرض',
            (string) count($errors),
            '0',
            (string) count($errors),
            $errors === [] ? 'ok' : 'failed',
            $errors,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function treasuryPolicyCheck(Store $store, string $asOf): array
    {
        $codes = array_values(array_filter([
            config('accounting.treasury_account_gl_codes.cash'),
            config('accounting.treasury_account_gl_codes.bank'),
            config('accounting.treasury_account_gl_codes.card'),
        ], fn ($code): bool => is_string($code) && $code !== ''));
        $accounts = DB::table('accounts')
            ->where('store_id', $store->id)
            ->whereIn('code', $codes)
            ->pluck('id', 'code');
        $details = [];

        foreach ($store->branches()->orderBy('id')->get() as $branch) {
            foreach ($accounts as $code => $accountId) {
                $net = $this->glNet($store, (int) $accountId, $asOf, branchId: (int) $branch->id);

                if (Decimal::compare($net, '0', 2) >= 0) {
                    continue;
                }

                $isCash = $code === (string) config('accounting.treasury_account_gl_codes.cash');
                $allowed = $isCash ? $branch->allow_negative_cash : $branch->allow_negative_bank;

                if (! $allowed) {
                    $details[] = [
                        'branch' => $branch->name,
                        'account' => $code,
                        'balance' => $net,
                    ];
                }
            }
        }

        return $this->check(
            'treasury_negative',
            'کنترل منفی‌بودن خزانه',
            (string) count($details),
            '0',
            (string) count($details),
            $details === [] ? 'ok' : 'failed',
            $details,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function bankReconciliationCheck(Store $store, string $asOf): array
    {
        $unmatched = DB::table('bank_statement_lines as lines')
            ->join('bank_statement_imports as imports', 'imports.id', '=', 'lines.import_id')
            ->where('imports.store_id', $store->id)
            ->whereDate('lines.transaction_date', '<=', $asOf)
            ->where('lines.status', 'unmatched')
            ->count();

        return $this->check(
            'bank_reconciliation',
            'مغایرت‌گیری صورت‌حساب بانکی',
            (string) $unmatched,
            '0',
            (string) $unmatched,
            $unmatched === 0 ? 'ok' : 'warning',
            $unmatched === 0 ? [] : [[
                'note' => 'خطوط تطبیق‌نشدهٔ صورت‌حساب بانکی وجود دارد.',
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function openPosSessionsCheck(Store $store): array
    {
        $count = DB::table('pos_sessions')
            ->where('store_id', $store->id)
            ->whereNull('closed_at')
            ->count();

        return $this->check(
            'open_pos_sessions',
            'شیفت‌های باز صندوق',
            (string) $count,
            '0',
            (string) $count,
            $count === 0 ? 'ok' : 'warning',
        );
    }

    private function glNet(
        Store $store,
        int $accountId,
        string $asOf,
        bool $creditSide = false,
        ?int $branchId = null,
    ): string {
        return Decimal::normalize((string) JournalEntryLine::query()
            ->where('account_id', $accountId)
            ->whereHas('journalEntry', fn ($query) => $query
                ->posted()
                ->where('store_id', $store->id)
                ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
                ->whereDate('entry_date', '<=', $asOf))
            ->selectRaw($creditSide
                ? 'COALESCE(SUM(credit - debit), 0) AS net'
                : 'COALESCE(SUM(debit - credit), 0) AS net')
            ->value('net'), 2);
    }

    private function accountId(Store $store, string $code): int
    {
        return (int) DB::table('accounts')
            ->where('store_id', $store->id)
            ->where('code', $code)
            ->value('id');
    }

    private function absolute(string $value): string
    {
        return Decimal::compare($value, '0', 2) < 0
            ? Decimal::multiply($value, '-1', 2)
            : $value;
    }

    /**
     * @param  array<int, array<string, mixed>>  $details
     * @return array<string, mixed>
     */
    private function check(
        string $code,
        string $label,
        string $difference,
        string $value,
        string $expected,
        string $status,
        array $details = [],
    ): array {
        return [
            'code' => $code,
            'label' => $label,
            'status' => $status,
            'difference' => $difference,
            'value' => $value,
            'expected' => $expected,
            'details' => $details,
        ];
    }
}
