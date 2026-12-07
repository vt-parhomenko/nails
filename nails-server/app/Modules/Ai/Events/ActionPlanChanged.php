<?php

namespace App\Modules\Ai\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * План дій змінився після показу (арх. 7.7, 8.5.1 кроки 8–9; задача 1.5.6): plan.updated — правка майстра, відхилення;
 * plan.executed — виконано чи відкочено. Після коміту — у топік користувача, що веде план (інші пристрої майстра).
 */
final readonly class ActionPlanChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  array<string, mixed>  $card
     */
    public function __construct(
        public string $tenantId,
        public string $userId,
        public string $planId,
        public string $type,
        public array $card,
    ) {}
}
