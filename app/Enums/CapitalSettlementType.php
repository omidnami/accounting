<?php

namespace App\Enums;

enum CapitalSettlementType: string
{
    case Cash = 'cash';
    case NonCash = 'non_cash';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'نقدی / بانکی',
            self::NonCash => 'غیرنقدی',
        };
    }
}
