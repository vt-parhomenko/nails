<?php

namespace App\Modules\Billing\Enums;

/**
 * Чи вартість фактична (usage_events.cost_status, арх. 8.9). estimated — оцінка (немає usage.cost у відповіді, SMS до
 * фінального статусу); її один раз переводять у final, а різниця йде в журнал як adjustment.
 */
enum CostStatus: string
{
    case Estimated = 'estimated';
    case Final = 'final';
}
