<?php

namespace App\Modules\Ai\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Нічна звірка (ai:reconcile-costs, арх. 8.9 кроки 5–6): витрата ключа prod за проміжок не збігається з usage_events
 * понад допуск. Алерт власнику системи з сумами (лише агрегати, без тенантів).
 */
final readonly class CostReconciliationMismatch implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $from,
        public string $to,
        public int $openRouterMicros,
        public int $recordedMicros,
    ) {}
}
