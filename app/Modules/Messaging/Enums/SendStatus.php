<?php

namespace App\Modules\Messaging\Enums;

/**
 * Результат відправки драйвером (SendResult, арх. 9.1): надіслано; одержувач заблокував бота (одразу наступний канал
 * ланцюжка); повторити пізніше (429, мережа, 5xx); остаточна помилка.
 */
enum SendStatus: string
{
    case Sent = 'sent';
    case Blocked = 'blocked';
    case RetryLater = 'retry_later';
    case Failed = 'failed';
}
