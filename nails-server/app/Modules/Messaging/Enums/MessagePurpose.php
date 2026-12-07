<?php

namespace App\Modules\Messaging\Enums;

/**
 * Призначення вихідного повідомлення для перевірки каналу (ChannelDriver::eligibility(), арх. 9.2): нагадування й
 * сповіщення (ініціює система — потрібен дозвіл каналу), розсилка майстра, відповідь у розмові (лише канал розмови,
 * для Instagram — у вікні 24 год).
 */
enum MessagePurpose: string
{
    case Reminder = 'reminder';
    case Notification = 'notification';
    case Broadcast = 'broadcast';
    case Reply = 'reply';

    /** Повідомлення ініціює система, а не відповідь на щойно отримане (Instagram дозволяє лише відповіді). */
    public function isProactive(): bool
    {
        return $this !== self::Reply;
    }
}
