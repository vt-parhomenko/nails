<?php

namespace App\Modules\Billing\Enums;

/**
 * Бюджет одного ходу (credit_allowances.run_budgets, арх. 8.9): найбільша собівартість однієї команди агента майстра,
 * ходу клієнтського агента й перевірки охоронця. Зупинку за бюджетом робить BudgetMiddleware (задача 1.5.2).
 */
enum RunBudget: string
{
    case MasterTurn = 'master_turn';
    case ClientTurn = 'client_turn';
    case GuardS1 = 'guard_s1';
    case GuardS2 = 'guard_s2';
}
