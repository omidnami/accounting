<?php

namespace App\Enums;

enum DocumentType: string
{
    case JournalEntry = 'journal_entry';
    case SalesInvoice = 'sales_invoice';
    case SalesReturn = 'sales_return';
    case PurchaseInvoice = 'purchase_invoice';
    case PurchaseReturn = 'purchase_return';
    case Quotation = 'quotation';
    case Receipt = 'receipt';
    case Payment = 'payment';
    case Check = 'check';
    case StockCount = 'stock_count';
    case InventoryTransfer = 'inventory_transfer';
    case TreasuryTransfer = 'treasury_transfer';
    case Expense = 'expense';
    case OtherIncome = 'other_income';
    case CapitalContribution = 'capital_contribution';
    case CapitalWithdrawal = 'capital_withdrawal';
    case PartyAdjustment = 'party_adjustment';
}
