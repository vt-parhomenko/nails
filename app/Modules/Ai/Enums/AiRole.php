<?php

namespace App\Modules\Ai\Enums;

use App\Modules\Billing\Enums\RunBudget;
use App\Modules\Billing\Enums\UsagePurpose;

/**
 * Роль виклику LLM (арх. 8.4): власний ланцюжок моделей, параметри й бюджет ходу. Ескалація агента майстра — окремий
 * ланцюжок зі своєю перевіркою параметрів (арх. 8.2). Налаштування — config ai.roles.{value}.
 */
enum AiRole: string
{
    case MasterAgent = 'master_agent';
    case MasterAgentEscalation = 'master_agent_escalation';
    case ClientAgent = 'client_agent';
    case GuardS1 = 'guard_s1';
    case GuardS2 = 'guard_s2';

    public function purpose(): UsagePurpose
    {
        return match ($this) {
            self::MasterAgent, self::MasterAgentEscalation => UsagePurpose::MasterAgent,
            self::ClientAgent => UsagePurpose::ClientAgent,
            self::GuardS1, self::GuardS2 => UsagePurpose::Guard,
        };
    }

    public function runBudget(): RunBudget
    {
        return match ($this) {
            self::MasterAgent, self::MasterAgentEscalation => RunBudget::MasterTurn,
            self::ClientAgent => RunBudget::ClientTurn,
            self::GuardS1 => RunBudget::GuardS1,
            self::GuardS2 => RunBudget::GuardS2,
        };
    }
}
