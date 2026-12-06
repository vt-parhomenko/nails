<?php

namespace App\Modules\Clients\Enums;

/**
 * Чому клієнтів склеєно (client_merges.reason, арх. 4.5): підтверджений телефон у каналі (етап 2) чи вручну майстром.
 * Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum MergeReason: string
{
    case VerifiedPhone = 'verified_phone';
    case Manual = 'manual';
}
