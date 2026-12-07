<?php

namespace App\Modules\Ai\Enums;

/**
 * Стан ходу (agent_turns.status, арх. 4.8, 8.5.1): queued → transcribing (лише аудіо) → running → completed | failed;
 * cancelled — майстер скасував хід або нова команда скасувала попередню (один активний хід на користувача).
 */
enum AgentTurnStatus: string
{
    case Queued = 'queued';
    case Transcribing = 'transcribing';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @return list<self> стани, у яких хід ще триває */
    public static function active(): array
    {
        return [self::Queued, self::Transcribing, self::Running];
    }

    public function isActive(): bool
    {
        return in_array($this, self::active(), true);
    }
}
