<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 429 ai_daily_limit (арх. 7.11, 8.9): денний ліміт AI тенанта вичерпано (оновиться о 00:00 за Києвом) — команду агенту
 * не прийнято, ручний інтерфейс працює далі.
 */
final class AiDailyLimit extends ApiProblem
{
    public const int STATUS = 429;

    public const string CODE = 'ai_daily_limit';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE, detail: (string) __('agent.failed.ai_daily_limit'));
    }
}
