<?php

namespace App\Services\Reporting;

use App\Models\Branch;
use App\Models\DimensionType;
use App\Models\Store;
use App\Services\Accounting\SettingService;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class GoodsInTransitReportService
{
    public function __construct(private readonly SettingService $settings) {}

    /**
     * @return array<string, mixed>
     */
    public function report(Store $store, string $asOf): array
    {
        $asOf = $asOf === '' ? now()->toDateString() : $asOf;
        $type = DimensionType::query()
            ->where('code', 'branch')
            ->where('is_active', true)
            ->first();
        $accountId = $this->settings->defaultAccountId('goods_in_transit', $store->id);
        $glRows = collect();

        if ($type !== null) {
            $glRows = DB::table('journal_entry_lines as lines')
                ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
                ->leftJoin('journal_entry_line_dimensions as dimensions', function ($join) use ($type): void {
                    $join->on('dimensions.journal_entry_line_id', '=', 'lines.id')
                        ->where('dimensions.dimension_type_id', '=', $type->id);
                })
                ->leftJoin('dimension_values as dv', 'dv.id', '=', 'dimensions.dimension_value_id')
                ->where('entries.store_id', $store->id)
                ->where('entries.status', 'posted')
                ->whereDate('entries.entry_date', '<=', $asOf)
                ->where('lines.account_id', $accountId)
                ->selectRaw('dv.branch_id as source_branch_id')
                ->selectRaw('COALESCE(SUM(lines.debit - lines.credit), 0) AS net')
                ->groupBy('dv.branch_id')
                ->get()
                ->keyBy(fn ($row): string => (string) ($row->source_branch_id ?? 'unassigned'));
        }

        $openRows = DB::table('inventory_transfers as transfers')
            ->join('inventory_transfer_items as items', 'items.inventory_transfer_id', '=', 'transfers.id')
            ->where('transfers.store_id', $store->id)
            ->whereIn('transfers.status', ['in_transit', 'partially_received'])
            ->select([
                'transfers.id as transfer_id',
                'transfers.transfer_number',
                'transfers.status',
                'transfers.transfer_date',
                'transfers.dispatched_at',
                'transfers.branch_id as source_branch_id',
                'transfers.destination_branch_id',
                'transfers.source_warehouse_id',
                'transfers.destination_warehouse_id',
            ])
            ->selectRaw('SUM(items.total_cost - items.received_total_cost - items.discrepancy_total_cost) AS remaining_cost')
            ->selectRaw('SUM(items.quantity - items.received_quantity - items.discrepancy_quantity) AS remaining_quantity')
            ->groupBy(
                'transfers.id',
                'transfers.transfer_number',
                'transfers.status',
                'transfers.transfer_date',
                'transfers.dispatched_at',
                'transfers.branch_id',
                'transfers.destination_branch_id',
                'transfers.source_warehouse_id',
                'transfers.destination_warehouse_id',
            )
            ->orderBy('transfers.transfer_date')
            ->orderBy('transfers.id')
            ->get();
        $branchNames = Branch::query()
            ->where('store_id', $store->id)
            ->pluck('name', 'id');
        $warehouseNames = DB::table('warehouses')
            ->where('store_id', $store->id)
            ->pluck('name', 'id');
        $openByBranch = $openRows->groupBy(fn ($row): string => (string) ($row->source_branch_id ?? 'unassigned'));
        $branchIds = $branchNames->keys()->map(fn ($id): string => (string) $id)
            ->merge($glRows->keys())
            ->merge($openByBranch->keys())
            ->unique();
        $branches = [];
        $glTotal = '0.00';
        $openTotal = '0.00';
        $oldestDays = 0;

        foreach ($branchIds as $branchId) {
            $glRow = $glRows->get($branchId);
            $gl = Decimal::normalize($glRow === null ? '0' : (string) $glRow->net, 2);
            $open = $openByBranch->get($branchId, collect());
            $openCost = $open->reduce(
                fn (string $sum, $row): string => Decimal::add($sum, (string) $row->remaining_cost, 2),
                '0.00',
            );
            $oldest = $open->map(fn ($row): int => $this->ageDays($row->dispatched_at, (string) $row->transfer_date))->max() ?? 0;
            $glTotal = Decimal::add($glTotal, $gl, 2);
            $openTotal = Decimal::add($openTotal, $openCost, 2);
            $oldestDays = max($oldestDays, $oldest);
            $branches[] = [
                'source_branch_id' => $branchId === 'unassigned' ? null : (int) $branchId,
                'source_branch' => $branchId === 'unassigned'
                    ? 'بدون Dimension شعبه'
                    : ($branchNames->get((int) $branchId) ?? 'نامشخص'),
                'gl_balance' => $gl,
                'open_cost' => $openCost,
                'difference' => Decimal::subtract($gl, $openCost, 2),
                'open_transfer_count' => $open->count(),
                'oldest_days' => $oldest,
                'transfers' => $open->map(fn ($row): array => [
                    'id' => (int) $row->transfer_id,
                    'transfer_number' => $row->transfer_number,
                    'status' => $row->status,
                    'transfer_date' => $row->transfer_date,
                    'age_days' => $this->ageDays($row->dispatched_at, (string) $row->transfer_date),
                    'source_branch' => $branchNames->get((int) $row->source_branch_id) ?? '—',
                    'destination_branch' => $branchNames->get((int) $row->destination_branch_id) ?? '—',
                    'source_warehouse' => $warehouseNames->get((int) $row->source_warehouse_id) ?? '—',
                    'destination_warehouse' => $warehouseNames->get((int) $row->destination_warehouse_id) ?? '—',
                    'remaining_quantity' => Decimal::normalize((string) $row->remaining_quantity, 3),
                    'remaining_cost' => Decimal::normalize((string) $row->remaining_cost, 2),
                ])->values()->all(),
            ];
        }

        return [
            'as_of' => $asOf,
            'account' => [
                'id' => $accountId,
                'code' => $this->settings->defaultAccountCode('goods_in_transit', $store->id),
            ],
            'summary' => [
                'gl_balance' => $glTotal,
                'open_cost' => $openTotal,
                'difference' => Decimal::subtract($glTotal, $openTotal, 2),
                'open_transfer_count' => $openRows->count(),
                'oldest_days' => $oldestDays,
                'reconciled' => Decimal::compare($glTotal, $openTotal, 2) === 0,
            ],
            'branches' => $branches,
        ];
    }

    private function ageDays(?string $dispatchedAt, string $transferDate): int
    {
        $date = $dispatchedAt !== null
            ? CarbonImmutable::parse($dispatchedAt)->toDateString()
            : $transferDate;

        return max(0, (int) CarbonImmutable::parse($date)->diffInDays(CarbonImmutable::today(), true));
    }
}
