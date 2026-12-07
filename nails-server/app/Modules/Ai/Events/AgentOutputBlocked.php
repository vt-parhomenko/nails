<?php

namespace App\Modules\Ai\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Хід агента майстра зупинено: canary-токен системного повідомлення з'явився у відповіді моделі чи в аргументах
 * інструмента (арх. 8.8.7; задача 1.5.8) — модель виконала чужу вказівку з даних. Алерт власнику системи без ПД: лише
 * тенант, хід і де саме (назва інструмента чи «answer»).
 */
final readonly class AgentOutputBlocked implements ShouldDispatchAfterCommit
{
    public function __construct(public string $tenantId, public string $turnId, public string $where) {}
}
