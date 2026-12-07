<?php

namespace App\Modules\Ai\Enums;

/**
 * Що позначає короткий ref сесії (agent_refs.entity_type, арх. 4.8, 8.5.3) і з якої літери він починається: c3 —
 * клієнтка, a7 — запис, s2 — послуга, m1 — майстер студії.
 */
enum AgentRefType: string
{
    case Client = 'client';
    case Appointment = 'appointment';
    case Service = 'service';
    case Staff = 'staff';

    public function prefix(): string
    {
        return match ($this) {
            self::Client => 'c',
            self::Appointment => 'a',
            self::Service => 's',
            self::Staff => 'm',
        };
    }
}
