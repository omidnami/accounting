<?php

namespace App\Enums;

enum BranchStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'پیش‌نویس',
            self::Active => 'فعال',
            self::Inactive => 'غیرفعال',
        };
    }

    public function isActive(): bool
    {
        return $this === self::Active;
    }
}
