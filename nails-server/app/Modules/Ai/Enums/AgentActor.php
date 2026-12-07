<?php

namespace App\Modules\Ai\Enums;

/**
 * Хто веде хід (agent_turns.actor, арх. 4.8): агент майстра в застосунку (1.5.5) чи клієнтський агент у месенджерах
 * (етап 2).
 */
enum AgentActor: string
{
    case MasterAgent = 'master_agent';
    case ClientAgent = 'client_agent';
}
