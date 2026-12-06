<?php

namespace App\Modules\Ai\Enums;

/**
 * Чим закінчився хід агента в шлюзі: модель відповіла (completed), вичерпано кроки (max_steps), наступний крок вийшов би
 * за бюджет ходу (budget, арх. 8.9 — частковий план відкидається) чи за межу часу ходу (timeout, арх. 8.2).
 */
enum StopReason: string
{
    case Completed = 'completed';
    case MaxSteps = 'max_steps';
    case Budget = 'budget';
    case Timeout = 'timeout';
}
