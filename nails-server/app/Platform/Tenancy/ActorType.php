<?php

namespace App\Platform\Tenancy;

/**
 * Хто діє в контексті тенанта (арх. 5.4).
 */
enum ActorType: string
{
    /** Учасник студії (членство в тенанті): майстер або власник через API чи адмінку. */
    case Membership = 'membership';

    /** Клієнт, який прийшов через канал (ідентичність Telegram, Viber тощо). */
    case Identity = 'identity';

    /** Система: задача черги, планувальник, консольна команда. */
    case System = 'system';
}
