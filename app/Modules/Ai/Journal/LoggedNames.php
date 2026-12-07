<?php

namespace App\Modules\Ai\Journal;

use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Clients\Data\ClientSummary;
use App\Modules\Identity\Data\Member;

/**
 * Імена для рядків однієї сторінки журналу дій (задача 1.6.6), зібрані кількома запитами через контракти модулів:
 * записи й клієнтки — лише видимі учаснику (VisibleToActor), майстри й послуги — тенанта. Живі дані, а не знімки
 * before/after: стерта клієнтка (client:erase) тут уже знеособлена чи її немає зовсім.
 */
final readonly class LoggedNames
{
    /**
     * @param  array<string, AppointmentDigest>  $appointments
     * @param  array<string, ClientSummary>  $clients
     * @param  array<string, string>  $staff  ім'я майстра за id
     * @param  array<string, string>  $services  назва послуги за id
     */
    public function __construct(
        public Member $viewer,
        public string $timezone,
        public array $appointments,
        public array $clients,
        public array $staff,
        public array $services,
    ) {}
}
