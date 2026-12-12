<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, array{column: string, old: string, new: string}> */
    private const SCOPES = [
        'stock_counts' => [
            'column' => 'count_number',
            'old' => 'stock_counts_count_number_unique',
            'new' => 'stock_counts_branch_number_unique',
        ],
        'inventory_transfers' => [
            'column' => 'transfer_number',
            'old' => 'inventory_transfers_transfer_number_unique',
            'new' => 'inventory_transfers_branch_number_unique',
        ],
        'treasury_transfers' => [
            'column' => 'transfer_number',
            'old' => 'treasury_transfers_transfer_number_unique',
            'new' => 'treasury_transfers_branch_number_unique',
        ],
        'treasury_vouchers' => [
            'column' => 'document_number',
            'old' => 'treasury_vouchers_document_number_unique',
            'new' => 'treasury_vouchers_branch_number_unique',
        ],
        'capital_transactions' => [
            'column' => 'document_number',
            'old' => 'capital_transactions_document_number_unique',
            'new' => 'capital_transactions_branch_number_unique',
        ],
        'party_adjustments' => [
            'column' => 'document_number',
            'old' => 'party_adjustments_document_number_unique',
            'new' => 'party_adjustments_branch_number_unique',
        ],
        'checks' => [
            'column' => 'document_number',
            'old' => 'checks_store_document_number_unique',
            'new' => 'checks_branch_number_unique',
        ],
    ];

    public function up(): void
    {
        foreach (self::SCOPES as $table => $scope) {
            $this->assertNoDuplicates($table, $scope['column']);

            Schema::table($table, function (Blueprint $blueprint) use ($scope): void {
                $blueprint->dropUnique($scope['old']);
                $blueprint->unique(
                    ['store_id', 'branch_id', 'fiscal_year_id', $scope['column']],
                    $scope['new'],
                );
            });
        }
    }

    public function down(): void
    {
        foreach (self::SCOPES as $table => $scope) {
            $duplicate = DB::table($table)
                ->select($scope['column'])
                ->selectRaw('COUNT(*) AS aggregate')
                ->groupBy($scope['column'])
                ->havingRaw('COUNT(*) > 1')
                ->first();

            if ($duplicate !== null) {
                throw new RuntimeException("Rollback blocked: {$scope['column']} is shared by multiple scopes.");
            }

            Schema::table($table, function (Blueprint $blueprint) use ($scope): void {
                $blueprint->dropUnique($scope['new']);
                $blueprint->unique(
                    $scope['old'] === 'checks_store_document_number_unique'
                        ? ['store_id', $scope['column']]
                        : [$scope['column']],
                    $scope['old'],
                );
            });
        }
    }

    private function assertNoDuplicates(string $table, string $column): void
    {
        $duplicate = DB::table($table)
            ->select('store_id', 'branch_id', 'fiscal_year_id', $column)
            ->selectRaw('COUNT(*) AS aggregate')
            ->groupBy('store_id', 'branch_id', 'fiscal_year_id', $column)
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicate !== null) {
            throw new RuntimeException("Duplicate scoped document numbers exist in {$table}.");
        }
    }
};
