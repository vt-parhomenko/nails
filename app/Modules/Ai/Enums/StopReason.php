<?php

namespace App\Modules\Ai\Enums;

/**
 * Чим закінчився хід агента в шлюзі: модель відповіла (completed), вичерпано кроки (max_steps), наступний крок вийшов би
 * за бюджет ходу (budget, арх. 8.9 — частковий план відкидається), за межу часу ходу (timeout, арх. 8.2) чи хід
 * скасовано (cancelled: майстер скасував або нова команда замінила цю, арх. 8.5.1); escalate — викликач попросив зупинити
 * спробу для ескалації на сильнішу модель (два невалідні propose_* поспіль, арх. 8.4; задача 1.5.6).
 */
enum StopReason: string
{
    case Completed = 'completed';
    case MaxSteps = 'max_steps';
    case Budget = 'budget';
    case Timeout = 'timeout';
    case Cancelled = 'cancelled';
    case Escalate = 'escalate';
}
