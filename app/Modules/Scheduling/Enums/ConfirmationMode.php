<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Підтвердження запису (арх. 4.4, 6.5): автоматично (confirmed) або майстром (pending).
 */
enum ConfirmationMode: string
{
    case Auto = 'auto';

    case Manual = 'manual';
}
