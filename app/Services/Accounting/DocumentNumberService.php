<?php

namespace App\Services\Accounting;

use App\Enums\DocumentType;
use App\Models\FiscalYear;

class DocumentNumberService
{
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

        return $sequence->allocate();
    }
}
