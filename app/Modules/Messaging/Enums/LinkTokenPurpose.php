<?php

namespace App\Modules\Messaging\Enums;

/**
 * Призначення короткого токена (channel_link_tokens.purpose, арх. 4.7): deep link ?start= з веб-сторінки в Telegram
 * чи callback-кнопка підтвердження. Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum LinkTokenPurpose: string
{
    case ClientLink = 'client_link';
    case Button = 'button';
}
