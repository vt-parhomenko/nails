<?php

namespace App\Modules\Ai\Enums;

/**
 * Стан плану дій (action_plans.status, арх. 8.5.4): draft — поки агент працює (майстер його не бачить); proposed —
 * картка показана й чекає підтвердження (до expires_at, далі — expired); executed / partially_executed — виконано
 * (частково — якщо група впала); rejected — майстер відхилив; superseded — уточнення дало нову версію плану; reverted —
 * план відкотили; discarded — чернетка ходу, що не дав плану (скасовано, помилка, ескалація почала заново).
 * confirmed і executing — проміжні стани всередині транзакції підтвердження, у БД після коміту не лишаються.
 */
enum PlanStatus: string
{
    case Draft = 'draft';
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
    case Executing = 'executing';
    case Executed = 'executed';
    case PartiallyExecuted = 'partially_executed';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Superseded = 'superseded';
    case Reverted = 'reverted';
    case Discarded = 'discarded';

    public function isExecuted(): bool
    {
        return $this === self::Executed || $this === self::PartiallyExecuted;
    }
}
