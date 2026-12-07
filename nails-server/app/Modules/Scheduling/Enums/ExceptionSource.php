<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Звідки взявся виняток розкладу (арх. 4.4): майстер у застосунку чи підтверджений план агента (AI-віха).
 */
enum ExceptionSource: string
{
    case Manual = 'manual';

    case Agent = 'agent';
}
