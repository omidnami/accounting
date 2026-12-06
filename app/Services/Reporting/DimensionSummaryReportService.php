<?php

namespace App\Services\Reporting;

use App\Models\DimensionType;
use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class DimensionSummaryReportService
{
    /**
     * @return array<string, mixed>
     */
    public function report(
        Store $store,
        string $from,
        string $to,
        ?int $branchId,
        string $typeCode,
    ): array {
        $type = DimensionType::query()
            ->where('code', $typeCode)
            ->where('is_active', true)
            ->where(function ($query) use ($store): void {
                $query->whereNull('store_id')
                    ->orWhere('store_id', $store->id);
            })
            ->orderByRaw('store_id IS NULL ASC')
            ->first();

        if (! $type) {
            return [
                'type' => ['code' => $typeCode, 'name' => $typeCode],
                'rows' => [],
                'unassigned' => null,
                'totals' => ['debit' => '0.00', 'credit' => '0.00', 'net' => '0.00'],
            ];
        }

        $accountTypes = $typeCode === 'cost_center'
            ? ['expense']
            : ['revenue', 'expense'];

        $base = DB::table('journal_entry_line_dimensions as dimensions')
            ->join('journal_entry_lines as lines', 'lines.id', '=', 'dimensions.journal_entry_line_id')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'lines.account_id')
            ->join('dimension_values as values', 'values.id', '=', 'dimensions.dimension_value_id')
            ->where('dimensions.dimension_type_id', $type->id)
            ->where('values.store_id', $store->id)
            ->where('entries.store_id', $store->id)
            ->where('entries.status', 'posted')
            ->where('entries.entry_kind', '!=', 'closing')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('journal_entries as original_entries')
                    ->whereColumn('original_entries.id', 'entries.reversal_of_id')
                    ->where('original_entries.entry_kind', 'closing');
            })
            ->whereIn('accounts.type', $accountTypes)
            ->whereDate('entries.entry_date', '>=', $from)
            ->whereDate('entries.entry_date', '<=', $to)
            ->when($branchId !== null, fn ($query) => $query->where('entries.branch_id', $branchId));

        $rows = (clone $base)
            ->select([
                'dimensions.dimension_value_id',
                'dimensions.value_code_snapshot as code',
                'dimensions.value_name_snapshot as name',
            ])
            ->selectRaw('SUM(lines.debit) as debit_total, SUM(lines.credit) as credit_total')
            ->groupBy('dimensions.dimension_value_id', 'dimensions.value_code_snapshot', 'dimensions.value_name_snapshot')
            ->orderBy('dimensions.value_code_snapshot')
            ->get()
            ->map(fn ($row): array => $this->row((array) $row))
            ->all();

        $assignedDebit = collect($rows)->reduce(
            fn (string $carry, array $row): string => Decimal::add($carry, $row['debit'], 2),
            '0.00',
        );
        $assignedCredit = collect($rows)->reduce(
            fn (string $carry, array $row): string => Decimal::add($carry, $row['credit'], 2),
            '0.00',
        );

        $unassigned = DB::table('journal_entry_lines as lines')
            ->join('journal_entries as entries', 'entries.id', '=', 'lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'lines.account_id')
            ->where('entries.store_id', $store->id)
            ->where('entries.status', 'posted')
            ->where('entries.entry_kind', '!=', 'closing')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('journal_entries as original_entries')
                    ->whereColumn('original_entries.id', 'entries.reversal_of_id')
                    ->where('original_entries.entry_kind', 'closing');
            })
            ->whereIn('accounts.type', $accountTypes)
            ->whereDate('entries.entry_date', '>=', $from)
            ->whereDate('entries.entry_date', '<=', $to)
            ->when($branchId !== null, fn ($query) => $query->where('entries.branch_id', $branchId))
            ->whereNotExists(function ($query) use ($type): void {
                $query->selectRaw('1')
                    ->from('journal_entry_line_dimensions')
                    ->whereColumn('journal_entry_line_dimensions.journal_entry_line_id', 'lines.id')
                    ->where('journal_entry_line_dimensions.dimension_type_id', $type->id);
            })
            ->selectRaw('SUM(lines.debit) as debit_total, SUM(lines.credit) as credit_total')
            ->first();

        $unassignedRow = null;

        if ($unassigned !== null && (Decimal::isPositive((string) ($unassigned->debit_total ?? 0))
            || Decimal::isPositive((string) ($unassigned->credit_total ?? 0)))) {
            $unassignedRow = $this->row([
                'dimension_value_id' => null,
                'code' => null,
                'name' => 'بدون تفصیلی',
                'debit_total' => $unassigned->debit_total,
                'credit_total' => $unassigned->credit_total,
            ]);
        }

        $totalDebit = Decimal::add($assignedDebit, $unassignedRow['debit'] ?? '0.00', 2);
        $totalCredit = Decimal::add($assignedCredit, $unassignedRow['credit'] ?? '0.00', 2);

        return [
            'type' => ['code' => $type->code, 'name' => $type->name],
            'rows' => $rows,
            'unassigned' => $unassignedRow,
            'totals' => [
                'debit' => $totalDebit,
                'credit' => $totalCredit,
                'net' => Decimal::subtract($totalDebit, $totalCredit, 2),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{dimension_value_id: int|null, code: string|null, name: string, debit: string, credit: string, net: string}
     */
    private function row(array $row): array
    {
        $debit = Decimal::normalize((string) ($row['debit_total'] ?? 0), 2);
        $credit = Decimal::normalize((string) ($row['credit_total'] ?? 0), 2);

        return [
            'dimension_value_id' => ($row['dimension_value_id'] ?? null) === null
                ? null
                : (int) $row['dimension_value_id'],
            'code' => $row['code'] ?? null,
            'name' => (string) ($row['name'] ?? ''),
            'debit' => $debit,
            'credit' => $credit,
            'net' => Decimal::subtract($debit, $credit, 2),
        ];
    }
}
