<?php

namespace App\Modules\Ai\Enums;

/**
 * Де майстер говорить з агентом (agent_sessions.surface, арх. 4.8): застосунок Android або веб-адмінка (етап 3).
 */
enum AgentSurface: string
{
    case App = 'app';
    case Web = 'web';
}
