<?php

namespace App\Modules\Messaging\Enums;

/** Напрям повідомлення (messages.direction, арх. 4.7). Перелік збігається з CHECK колонки (тест звіряє їх). */
enum MessageDirection: string
{
    case In = 'in';
    case Out = 'out';
}
