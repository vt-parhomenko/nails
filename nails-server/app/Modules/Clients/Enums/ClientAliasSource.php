<?php

namespace App\Modules\Clients\Enums;

/**
 * Звідки розмовна назва клієнта (client_aliases.source, арх. 4.5): вибір майстра в картці агента («Лена» → Олена П.)
 * чи задана вручну. Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum ClientAliasSource: string
{
    case StaffChoice = 'staff_choice';
    case Manual = 'manual';
}
