<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 409 plan_expired (арх. 7.11, 8.5.4): строк плану минув (15 хв [П]) — повторіть команду. Розширення card — картка плану.
 */
final class PlanExpired extends ApiProblem
{
    public const int STATUS = 409;

    public const string CODE = 'plan_expired';

    /**
     * @param  array<string, mixed>  $card
     */
    public function __construct(array $card)
    {
        parent::__construct(self::STATUS, self::CODE, detail: (string) __('agent.plan.expired_detail'), extensions: ['card' => $card]);
    }
}
