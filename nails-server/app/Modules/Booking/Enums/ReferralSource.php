<?php

namespace App\Modules\Booking\Enums;

/**
 * Мітка src посилання на сторінку запису (appointments.referral_src, арх. 4.6, 7.4 «Поділитись»).
 */
enum ReferralSource: string
{
    case Qr = 'qr';

    case Instagram = 'ig';

    case Link = 'link';

    case Telegram = 'tg';
}
