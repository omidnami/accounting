<?php

namespace App\Modules\Pos\Services;

use App\Modules\Pos\Contracts\PosReceiptLinker;

class NullPosReceiptLinker implements PosReceiptLinker
{
    public function tenderIdForReceipt(int $receiptId, int $storeId): ?int
    {
        return null;
    }
}
