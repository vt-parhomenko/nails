<?php

namespace App\Modules\Billing\Enums;

/**
 * Результат платного виклику (usage_events.status): ok, error (виклик не вдався, але провайдер узяв плату) і refunded
 * (кредити повернуто: SMS із фінальним статусом Rejected, Failed, Cancelled — етап 2, арх. 8.9).
 */
enum UsageStatus: string
{
    case Ok = 'ok';
    case Error = 'error';
    case Refunded = 'refunded';
}
