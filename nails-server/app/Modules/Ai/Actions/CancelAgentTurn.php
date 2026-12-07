<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\AgentTurnStatus;
use App\Modules\Ai\Support\AgentTurnRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Скасувати хід агента майстра (POST /agent/turns/{id}/cancel, арх. 8.5.1; задача 1.5.5), якщо він ще триває: задача
 * ходу перевіряє стан перед кожним кроком LLM і після розпізнавання й не публікує результату скасованого ходу.
 * Завершений хід не змінюється.
 */
final class CancelAgentTurn
{
    /**
     * @return bool чи скасовано саме зараз
     */
    public function handle(Connection $db, string $turnId, CarbonImmutable $now): bool
    {
        return AgentTurnRows::updateActive($db, $turnId, [
            'status' => AgentTurnStatus::Cancelled->value,
            'finished_at' => AgentTurnRows::at($now),
        ], $now);
    }
}
