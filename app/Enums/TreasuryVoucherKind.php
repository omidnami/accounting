<?php

namespace App\Enums;

enum TreasuryVoucherKind: string
{
    case Expense = 'expense';
    case OtherIncome = 'other_income';

    public function label(): string
    {
        return match ($this) {
            self::Expense => 'هزینه',
            self::OtherIncome => 'سایر درآمد',
        };
    }

    public function documentType(): DocumentType
    {
        return match ($this) {
            self::Expense => DocumentType::Expense,
            self::OtherIncome => DocumentType::OtherIncome,
        };
    }
}
