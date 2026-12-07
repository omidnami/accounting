<?php

namespace App\Enums;

enum BankStatementMatchType: string
{
    case Auto = 'auto';
    case Manual = 'manual';
}
