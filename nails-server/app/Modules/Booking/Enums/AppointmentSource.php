<?php

namespace App\Modules\Booking\Enums;

/**
 * Звідки прийшов запис (appointments.source, арх. 4.6).
 */
enum AppointmentSource: string
{
    case Web = 'web';

    case TelegramMiniApp = 'telegram_mini_app';

    case TelegramChat = 'telegram_chat';

    case Viber = 'viber';

    case Instagram = 'instagram';

    case StaffApp = 'staff_app';

    case StaffVoice = 'staff_voice';

    case WebAdmin = 'web_admin';
}
