<?php

namespace App\Modules\Messaging\Enums;

/**
 * Абстрактна кнопка вихідного повідомлення (арх. 13.1): драйвер рендерить її нативно — Telegram web_app чи callback,
 * SMS — посилання в тексті, Instagram — quick reply.
 */
enum ButtonKind: string
{
    case Book = 'book';
    case Reschedule = 'reschedule';
    case Cancel = 'cancel';
    case ConfirmPlan = 'confirm_plan';
    case SharePhone = 'share_phone';
    case CallMaster = 'call_master';
}
