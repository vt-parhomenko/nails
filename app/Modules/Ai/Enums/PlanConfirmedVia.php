<?php

namespace App\Modules\Ai\Enums;

/**
 * Як план підтверджено (action_plans.confirmed_via, арх. 4.8): у застосунку, у веб-адмінці, кнопкою чи «так» у
 * месенджері (клієнтський агент, етап 2), snackbar «Відмінити» (відкат одразу).
 */
enum PlanConfirmedVia: string
{
    case App = 'app';
    case Web = 'web';
    case Button = 'button';
    case TextYes = 'text_yes';
    case Snackbar = 'snackbar';
}
