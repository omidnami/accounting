<?php

namespace App\Enums;

enum ValuationMethod: string
{
    case MovingAverage = 'moving_average';
    case Fifo = 'fifo';

    public function label(): string
    {
        return match ($this) {
            self::MovingAverage => 'میانگین موزون متحرک',
            self::Fifo => 'FIFO',
        };
    }
}
