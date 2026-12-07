<?php

namespace App\Services\Reporting;

use App\Models\Store;
use App\Support\Decimal;
use Illuminate\Support\Facades\DB;

class CenterOperationsReportService
{
    /**
     * @return array<string, mixed>
     */
    public function report(
        Store $store,
        string $from,
        string $to,
        ?int $branchId,
    ): array {
        return [
            'sales' => $this->summarize(
                $store,
                $from,
                $to,
                $branchId,
                'sales',
                'profit_center_dimension_value_id',
            ),
            'purchases' => $this->summarize(
                $store,
                $from,
                $to,
                $branchId,
                'purchase',
                'cost_center_dimension_value_id',
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summarize(
        Store $store,
        string $from,
        string $to,
        ?int $branchId,
        string $type,
        string $centerColumn,
    ): array {
        $returnType = $type === 'sales' ? 'sales_return' : 'purchase_return';
        $prefix = $type === 'sales' ? 'profit_center' : 'cost_center';
        $codeSnapshot = "invoices.{$prefix}_code_snapshot";
        $nameSnapshot = "invoices.{$prefix}_name_snapshot";

        $base = DB::table('invoices')
            ->where('invoices.store_id', $store->id)
            ->whereIn('invoices.type', [$type, $returnType])
            ->where(function ($query) use ($type, $returnType): void {
                $query->where(function ($query) use ($type): void {
                    $query->where('invoices.type', $type)
                        ->whereIn('invoices.status', ['confirmed', 'partially_paid', 'paid', 'reversed']);
                })->orWhere(function ($query) use ($returnType): void {
                    $query->where('invoices.type', $returnType)
                        ->where('invoices.status', 'confirmed');
                });
            })
            ->whereDate('invoices.invoice_date', '>=', $from)
            ->whereDate('invoices.invoice_date', '<=', $to)
            ->when($branchId !== null, fn ($query) => $query->where('invoices.branch_id', $branchId));

        $rows = (clone $base)
            ->leftJoin('dimension_values as centers', 'centers.id', '=', 'invoices.'.$centerColumn)
            ->whereNotNull('invoices.'.$centerColumn)
            ->select([
                'centers.id as dimension_value_id',
                DB::raw("COALESCE({$codeSnapshot}, centers.code) as code"),
                DB::raw("COALESCE({$nameSnapshot}, centers.name) as name"),
            ])
            ->selectRaw(
                'SUM(CASE WHEN invoices.type = ? THEN 1 ELSE 0 END) as invoice_count',
                [$type],
            )
            ->selectRaw(
                'SUM(CASE WHEN invoices.type = ? THEN (invoices.total - invoices.tax_total) ELSE -(invoices.total - invoices.tax_total) END) as total',
                [$type],
            )
            ->groupByRaw("centers.id, COALESCE({$codeSnapshot}, centers.code), COALESCE({$nameSnapshot}, centers.name)")
            ->orderByRaw("COALESCE({$codeSnapshot}, centers.code)")
            ->get()
            ->map(fn ($row): array => [
                'dimension_value_id' => (int) $row->dimension_value_id,
                'code' => $row->code,
                'name' => $row->name,
                'invoice_count' => (int) $row->invoice_count,
                'total' => Decimal::normalize((string) $row->total, 2),
            ])
            ->all();

        $assigned = collect($rows)->reduce(
            fn (string $carry, array $row): string => Decimal::add($carry, $row['total'], 2),
            '0.00',
        );

        $unassigned = (clone $base)
            ->whereNull('invoices.'.$centerColumn)
            ->selectRaw(
                'SUM(CASE WHEN invoices.type = ? THEN 1 ELSE 0 END) as invoice_count',
                [$type],
            )
            ->selectRaw(
                'SUM(CASE WHEN invoices.type = ? THEN (invoices.total - invoices.tax_total) ELSE -(invoices.total - invoices.tax_total) END) as total',
                [$type],
            )
            ->first();

        $unassignedRow = null;

        if ($unassigned !== null && (int) $unassigned->invoice_count > 0) {
            $unassignedRow = [
                'dimension_value_id' => null,
                'code' => null,
                'name' => 'بدون تفصیلی',
                'invoice_count' => (int) $unassigned->invoice_count,
                'total' => Decimal::normalize((string) $unassigned->total, 2),
            ];
        }

        return [
            'rows' => $rows,
            'unassigned' => $unassignedRow,
            'totals' => [
                'invoice_count' => collect($rows)->sum('invoice_count') + ($unassignedRow['invoice_count'] ?? 0),
                'total' => Decimal::add($assigned, $unassignedRow['total'] ?? '0.00', 2),
            ],
        ];
    }
}
