<?php

namespace App\Modules\Pos\Contracts;

interface PosReceiptLinker
{
    public function tenderIdForReceipt(int $receiptId, int $storeId): ?int;
}
