<?php

namespace App\Enums;

enum TreasurySettlementType: string
{
    case Cash = 'cash';
    case Accrued = 'accrued';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'نقدی / بانکی',
            self::Accrued => 'تعهدی',
        };
    }
}
