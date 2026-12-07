<?php

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * Кредитів періоду не вистачає на оцінку виклику (spent + est > granted, арх. 8.9): виклик не робиться. Для API —
 * 402 credits_exhausted (арх. 7.11), для агента — повідомлення й ручний режим (1.5.5).
 */
final class InsufficientCredits extends RuntimeException
{
    public function __construct(public readonly string $tenantId)
    {
        parent::__construct("Tenant [{$tenantId}] has no credits left for this call.");
    }
}
