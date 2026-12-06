<?php

namespace App\Modules\Pos\Services;

use App\Models\PosTender;
use App\Models\Store;
use App\Modules\ModuleManager;
use App\Modules\Pos\Contracts\PosReceiptLinker;

class DatabasePosReceiptLinker implements PosReceiptLinker
{
    public function __construct(
        private readonly ModuleManager $modules,
    ) {}

    public function tenderIdForReceipt(int $receiptId, int $storeId): ?int
    {
        $store = Store::query()->find($storeId);

        if ($store === null || ! $this->modules->enabled('pos', $store)) {
            return null;
        }

        return PosTender::query()
            ->where('receipt_id', $receiptId)
            ->value('id');
    }
}
