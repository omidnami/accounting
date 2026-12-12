<?php

namespace App\Services\Accounting;

use App\Enums\DocumentType;
use App\Models\FiscalYear;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DocumentNumberService
{
    /**
     * @var array<string, array{0: string, 1: string}>
     */
    private const NUMBER_COLUMNS = [
        'journal_entry' => ['journal_entries', 'entry_number'],
        'sales_invoice' => ['invoices', 'invoice_number'],
        'sales_return' => ['invoices', 'invoice_number'],
        'purchase_invoice' => ['invoices', 'invoice_number'],
        'purchase_return' => ['invoices', 'invoice_number'],
        'quotation' => ['invoices', 'invoice_number'],
        'receipt' => ['receipts', 'receipt_number'],
        'payment' => ['payments', 'payment_number'],
        'check' => ['checks', 'document_number'],
        'stock_count' => ['stock_counts', 'count_number'],
        'inventory_transfer' => ['inventory_transfers', 'transfer_number'],
        'treasury_transfer' => ['treasury_transfers', 'transfer_number'],
        'expense' => ['treasury_vouchers', 'document_number'],
        'other_income' => ['treasury_vouchers', 'document_number'],
        'capital_contribution' => ['capital_transactions', 'document_number'],
        'capital_withdrawal' => ['capital_transactions', 'document_number'],
        'party_adjustment' => ['party_adjustments', 'document_number'],
    ];

    public function __construct(
        private readonly DocumentSequenceProvisioningService $sequences,
    ) {}

    public function next(
        int $storeId,
        int $branchId,
        int $fiscalYearId,
        DocumentType $documentType,
    ): string {
        $fiscalYear = FiscalYear::query()
            ->where('store_id', $storeId)
            ->findOrFail($fiscalYearId);

        $sequence = $this->sequences->ensure(
            $storeId,
            $branchId,
            $fiscalYear,
            $documentType,
        );

        for ($attempt = 0; $attempt < 50; $attempt++) {
            $number = $sequence->allocate();

            if (! $this->numberExists($documentType, $number, $storeId, $branchId, $fiscalYearId)) {
                return $number;
            }
        }

        throw new DomainException(
            'شماره‌گذاری به تداخل پیوسته رسید؛ الگو یا شمارهٔ بعدی را اصلاح کنید.',
        );
    }

    public function numberExists(
        DocumentType $type,
        string $number,
        ?int $storeId = null,
        ?int $branchId = null,
        ?int $fiscalYearId = null,
    ): bool {
        [$table, $column] = self::NUMBER_COLUMNS[$type->value];

        if (! Schema::hasTable($table)) {
            return false;
        }

        return DB::table($table)
            ->where($column, $number)
            ->when($storeId !== null, fn ($query) => $query->where('store_id', $storeId))
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when($fiscalYearId !== null, fn ($query) => $query->where('fiscal_year_id', $fiscalYearId))
            ->exists();
    }
}
