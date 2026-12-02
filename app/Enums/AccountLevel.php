<?php

namespace App\Enums;

enum AccountLevel: string
{
    case General = 'general';
    case ClassLevel = 'class';
    case Subsidiary = 'subsidiary';
}
