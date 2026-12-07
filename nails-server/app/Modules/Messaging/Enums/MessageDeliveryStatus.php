<?php

namespace App\Modules\Messaging\Enums;

/**
 * Доставка вихідного повідомлення (messages.delivery_status, арх. 4.7): у вхідних — null. Telegram звітів про доставку
 * не дає (успіх — 200, арх. 9.1), delivered — від DLR TurboSMS. Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum MessageDeliveryStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Failed = 'failed';
}
