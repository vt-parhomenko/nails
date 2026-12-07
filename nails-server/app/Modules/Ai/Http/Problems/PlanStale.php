<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 409 plan_stale (арх. 7.11, 8.5.4): версія плану застаріла (правка з іншого пристрою, план замінено новою командою,
 * відхилено чи виконано) або під час підтвердження змінилися передумови — наприклад, слот щойно зайняв клієнт. Розширення
 * card — свіжа картка плану (з новою версією, якщо план ще можна підтвердити).
 */
final class PlanStale extends ApiProblem
{
    public const int STATUS = 409;

    public const string CODE = 'plan_stale';

    /**
     * @param  array<string, mixed>  $card
     */
    public function __construct(array $card)
    {
        parent::__construct(self::STATUS, self::CODE, detail: (string) __('agent.plan.stale_detail'), extensions: ['card' => $card]);
    }
}
