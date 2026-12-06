<?php

namespace App\Modules\Clients\Enums;

/**
 * Канал ідентичності клієнта (channel_identities.channel, арх. 4.5). Самі канали з'являються на етапі 2 (2.1.1);
 * перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum IdentityChannel: string
{
    case Telegram = 'telegram';
    case Viber = 'viber';
    case Instagram = 'instagram';
    case Sms = 'sms';
}
