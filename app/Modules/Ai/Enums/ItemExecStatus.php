<?php

namespace App\Modules\Ai\Enums;

/**
 * Стан виконання пункту (action_items.exec_status): pending — ще не підтверджено; executed; failed — група пункту
 * відкотилася; skipped — пункт вимкнено чи не підтверджено.
 */
enum ItemExecStatus: string
{
    case Pending = 'pending';
    case Executed = 'executed';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
