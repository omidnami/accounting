<?php

namespace App\Enums;

enum TreasuryReversalType: string
{
    case Receipt = 'receipt';
    case Payment = 'payment';
    case Allocation = 'treasury_allocation';
    case Netting = 'treasury_netting';
    case Transfer = 'treasury_transfer';
    case Voucher = 'treasury_voucher';
    case Capital = 'capital_transaction';

    public function label(): string
    {
        return match ($this) {
            self::Receipt => 'دریافت',
            self::Payment => 'پرداخت',
            self::Allocation => 'تخصیص وجه',
            self::Netting => 'تهاتر حساب‌ها',
            self::Transfer => 'انتقال وجه',
            self::Voucher => 'هزینه/سایر درآمد',
            self::Capital => 'آورده/برداشت سرمایه',
        };
    }
}
