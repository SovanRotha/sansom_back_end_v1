<?php

namespace App\Enums;

enum FinancialAccountType: string
{
    case Cash = 'cash';
    case Bank = 'bank';
    case Checking = 'checking';
    case Savings = 'savings';
    case FixedSavings = 'fixed_savings';
    case CreditCard = 'credit_card';
    case Investment = 'investment';
    case Wallet = 'wallet';
    case Loan = 'loan';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Bank => 'Bank account',
            self::Checking => 'Checking account',
            self::Savings => 'Normal savings',
            self::FixedSavings => 'Fixed savings',
            self::CreditCard => 'Credit card',
            self::Investment => 'Investment account',
            self::Wallet => 'Digital wallet',
            self::Loan => 'Loan',
        };
    }
}
