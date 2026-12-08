<?php

namespace App\Enums;

enum PartyAdjustmentEffect: string
{
    case IncreaseReceivable = 'increase_receivable';
    case DecreaseReceivable = 'decrease_receivable';
    case IncreasePayable = 'increase_payable';
    case DecreasePayable = 'decrease_payable';

    public function label(): string
    {
        return match ($this) {
            self::IncreaseReceivable => 'افزایش طلب مشتری',
            self::DecreaseReceivable => 'کاهش طلب مشتری',
            self::IncreasePayable => 'افزایش بدهی تأمین‌کننده',
            self::DecreasePayable => 'کاهش بدهی تأمین‌کننده',
        };
    }

    public function isReceivable(): bool
    {
        return in_array($this, [
            self::IncreaseReceivable,
            self::DecreaseReceivable,
        ], true);
    }

    public function isIncrease(): bool
    {
        return in_array($this, [
            self::IncreaseReceivable,
            self::IncreasePayable,
        ], true);
    }
}
