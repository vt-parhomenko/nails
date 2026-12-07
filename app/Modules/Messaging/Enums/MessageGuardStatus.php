<?php

namespace App\Modules\Messaging\Enums;

/**
 * Вердикт охоронця для повідомлення клієнта (messages.guard_status, арх. 4.7, 8.8): ще не перевірялось, у черзі,
 * безпечне, підозріле, інджекшен. Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum MessageGuardStatus: string
{
    case Unchecked = 'unchecked';
    case Pending = 'pending';
    case Benign = 'benign';
    case Suspicious = 'suspicious';
    case Injection = 'injection';
}
