<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\ReferralSource;
use Carbon\CarbonImmutable;

/**
 * Запит клієнта зі сторінки запису (POST /api/public/v1/{slug}/bookings, арх. 7.5) після валідації:
 * телефон уже в E.164, ім'я нормалізоване, час — момент (будь-який зсув).
 */
final readonly class PublicBooking
{
    /**
     * @param  list<string>  $addonIds
     */
    public function __construct(
        public string $serviceId,
        public array $addonIds,
        /** null — не вказано: єдиний майстер онлайн-запису або «будь-який вільний» (арх. 6.4). */
        public ?string $staffId,
        public CarbonImmutable $start,
        public string $name,
        public string $phoneE164,
        public string $consentVersion,
        public ?ReferralSource $referral,
        public ?string $clientIp,
        public ?string $userAgent,
    ) {}
}
