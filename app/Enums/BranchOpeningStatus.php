<?php

namespace App\Enums;

enum BranchOpeningStatus: string
{
    case Pending = 'pending';
    case ZeroOpening = 'zero_opening';
    case Posted = 'posted';

    public function allowsActivation(): bool
    {
        return in_array($this, [self::ZeroOpening, self::Posted], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار Opening',
            self::ZeroOpening => 'شعبهٔ صفر',
            self::Posted => 'Opening ثبت‌شده',
        };
    }
}
