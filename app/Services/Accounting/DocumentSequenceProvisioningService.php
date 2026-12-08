<?php

namespace App\Services\Accounting;

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use Illuminate\Database\UniqueConstraintViolationException;

class DocumentSequenceProvisioningService
{
    public const DEFAULT_PATTERN = '{prefix}{number}';

    public const RESET_FISCAL_YEAR = 'fiscal_year';

    public const RESET_NEVER = 'never';

    private const PREFIXES = [
        'journal_entry' => 'JE-',
        'sales_invoice' => 'SI-',
        'sales_return' => 'SR-',
        'purchase_invoice' => 'PI-',
        'purchase_return' => 'PR-',
        'quotation' => 'QT-',
        'receipt' => 'RC-',
        'payment' => 'PY-',
        'check' => 'CK-',
        'stock_count' => 'STK-',
        'inventory_transfer' => 'TRF-',
        'treasury_transfer' => 'TT-',
        'expense' => 'EXP-',
        'other_income' => 'OI-',
        'capital_contribution' => 'CAP-',
        'capital_withdrawal' => 'WDR-',
        'party_adjustment' => 'ADJ-',
    ];

    public function ensure(
        int $storeId,
        int $branchId,
        FiscalYear $fiscalYear,
        DocumentType $type,
    ): DocumentSequence {
        $existing = DocumentSequence::query()
            ->for($storeId, $branchId, $fiscalYear->id, $type)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DocumentSequence::query()->create([
                'store_id' => $storeId,
                'branch_id' => $branchId,
                'fiscal_year_id' => $fiscalYear->id,
                'document_type' => $type,
                'prefix' => $this->defaultPrefix($type, $fiscalYear),
                'pattern' => self::DEFAULT_PATTERN,
                'next_number' => $this->startingNumber($storeId, $branchId, $fiscalYear, $type),
                'padding' => 6,
                'reset_policy' => self::RESET_FISCAL_YEAR,
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException) {
            return DocumentSequence::query()
                ->for($storeId, $branchId, $fiscalYear->id, $type)
                ->firstOrFail();
        }
    }

    public function ensureForFiscalYear(FiscalYear $fiscalYear): void
    {
        $branches = Branch::query()
            ->where('store_id', $fiscalYear->store_id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($branches as $branch) {
            foreach (DocumentType::cases() as $type) {
                $this->ensure($fiscalYear->store_id, $branch->id, $fiscalYear, $type);
            }
        }
    }

    public function ensureForBranch(Branch $branch): void
    {
        $years = FiscalYear::query()
            ->where('store_id', $branch->store_id)
            ->orderBy('id')
            ->get();

        foreach ($years as $year) {
            foreach (DocumentType::cases() as $type) {
                $this->ensure($branch->store_id, $branch->id, $year, $type);
            }
        }
    }

    public function defaultPrefix(DocumentType $type, FiscalYear $fiscalYear): string
    {
        return self::PREFIXES[$type->value].$fiscalYear->title.'-';
    }

    private function startingNumber(
        int $storeId,
        int $branchId,
        FiscalYear $fiscalYear,
        DocumentType $type,
    ): int {
        $previousYear = FiscalYear::query()
            ->where('store_id', $storeId)
            ->where('ends_on', '<', $fiscalYear->starts_on)
            ->orderByDesc('ends_on')
            ->first();

        if ($previousYear === null) {
            return 1;
        }

        $previous = DocumentSequence::query()
            ->for($storeId, $branchId, $previousYear->id, $type)
            ->first();

        if ($previous === null || $previous->reset_policy !== self::RESET_NEVER) {
            return 1;
        }

        return max(1, (int) $previous->next_number);
    }
}
