<?php

namespace App\Platform\Audit;

/**
 * Хто виконав дію — для журналів і полів «ким» (глосарій, арх. 1.4): action_log.actor_type,
 * appointment_events.actor_type, appointments.created_by_type і cancelled_by.
 *
 * Перелік збігається з CHECK-обмеженнями цих колонок (тест звіряє їх). Не плутати з
 * App\Platform\Tenancy\ActorType: той описує, від чийого імені виконується запит у контексті тенанта.
 */
enum ActorKind: string
{
    /** Майстер або власник через застосунок чи адмінку. */
    case Staff = 'staff';

    /** Голосовий агент майстра (план, підтверджений майстром). */
    case MasterAgent = 'master_agent';

    /** Клієнтський агент у месенджерах. */
    case ClientAgent = 'client_agent';

    /** Клієнт на веб-сторінці запису або за посиланням керування записом. */
    case ClientWeb = 'client_web';

    /** Клієнт у Telegram Mini App. */
    case ClientTgApp = 'client_tg_app';

    /** Система: планувальник, задачі черги. */
    case System = 'system';

    /** Оператор через консольні команди. */
    case Ops = 'ops';

    /** Клієнт (сторінка, Mini App, клієнтський агент): змінює лише свій запис і лише до його початку (задача 1.3.3). */
    public function isClient(): bool
    {
        return $this === self::ClientWeb || $this === self::ClientTgApp || $this === self::ClientAgent;
    }
}
