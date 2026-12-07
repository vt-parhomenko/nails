<?php

namespace App\Modules\Ai\Enums;

/**
 * Звідки план (action_plans.origin, арх. 4.8): агент майстра, клієнтський агент (етап 2), ручний (швидкий запис зі слота
 * без LLM — ще не зроблено) чи відкат попереднього плану (undo).
 */
enum PlanOrigin: string
{
    case MasterAgent = 'master_agent';
    case ClientAgent = 'client_agent';
    case Manual = 'manual';
    case Undo = 'undo';
}
