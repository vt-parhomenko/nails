<?php

namespace App\Modules\Billing\Enums;

/**
 * Вид запису журналу кредитів (credit_ledger.entry_type, арх. 4.9): нарахування за період і разове поповнення (grant),
 * списання за виклик (usage), корекція оцінки до факту (adjustment), згоряння залишку 1 числа (expiry) і повернення
 * (refund).
 */
enum LedgerEntryType: string
{
    case Grant = 'grant';
    case Usage = 'usage';
    case Adjustment = 'adjustment';
    case Expiry = 'expiry';
    case Refund = 'refund';
}
