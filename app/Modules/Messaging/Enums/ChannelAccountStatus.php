<?php

namespace App\Modules\Messaging\Enums;

/**
 * Стан підключеного каналу (channel_accounts.status, арх. 4.7, 13.2.2): підключається, працює, токен відкликано,
 * вебхук указує не на нас, відключено. Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum ChannelAccountStatus: string
{
    case Connecting = 'connecting';
    case Active = 'active';
    case TokenInvalid = 'token_invalid';
    case WebhookMismatch = 'webhook_mismatch';
    case Disabled = 'disabled';
}
