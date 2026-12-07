<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\ReferralSource;

/**
 * Скільки записів періоду прийшло з джерела (appointments.source) з міткою посилання (referral_src, null — без
 * мітки), задача 1.2.10.
 */
final readonly class SourceUsage
{
    public function __construct(
        public AppointmentSource $source,
        public ?ReferralSource $referralSrc,
        public int $appointments,
    ) {}
}
