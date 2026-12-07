<?php

namespace App\Modules\Ai\Enums;

use App\Platform\Audit\ActorKind;

/**
 * Фільтр «хто» журналу дій (GET /action-log?actor[]=…, задача 1.6.6): групи акторів action_log (глосарій 1.4), як
 * їх розрізняє майстер.
 */
enum ActionLogActor: string
{
    /** Помічник: агент майстра (план, підтверджений майстром) і клієнтський агент (етап 2). */
    case Assistant = 'assistant';

    /** Майстер чи власниця вручну в застосунку. */
    case Staff = 'staff';

    /** Клієнтка: сторінка запису, посилання керування, Mini App. */
    case Client = 'client';

    /** Автоматично (планувальник, задачі) і служба підтримки (консоль оператора). */
    case System = 'system';

    /**
     * @return list<ActorKind>
     */
    public function kinds(): array
    {
        return match ($this) {
            self::Assistant => [ActorKind::MasterAgent, ActorKind::ClientAgent],
            self::Staff => [ActorKind::Staff],
            self::Client => [ActorKind::ClientWeb, ActorKind::ClientTgApp],
            self::System => [ActorKind::System, ActorKind::Ops],
        };
    }
}
