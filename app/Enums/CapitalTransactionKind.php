<?php

namespace App\Enums;

enum CapitalTransactionKind: string
{
    case Contribution = 'contribution';
    case Withdrawal = 'withdrawal';

    public function label(): string
    {
        return match ($this) {
            self::Contribution => 'آورده سرمایه',
            self::Withdrawal => 'برداشت سرمایه',
        };
    }

    public function documentType(): DocumentType
    {
        return match ($this) {
            self::Contribution => DocumentType::CapitalContribution,
            self::Withdrawal => DocumentType::CapitalWithdrawal,
        };
    }
}
