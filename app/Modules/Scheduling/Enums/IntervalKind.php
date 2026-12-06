<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Інтервал тижневого шаблону (арх. 4.4): робочий час або перерва.
 */
enum IntervalKind: string
{
    case Work = 'work';

    case Break = 'break';
}
