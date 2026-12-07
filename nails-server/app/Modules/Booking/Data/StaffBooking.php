<?php

namespace App\Modules\Booking\Data;

use Carbon\CarbonImmutable;

/**
 * Запис майстром (POST /api/v1/appointments, задача 1.2.5) після валідації: майстер уже визначено (вказаний або сам
 * учасник), телефон нового клієнта — у E.164. Клієнт — наявний ($clientId) або новий з іменем і, можливо, телефоном.
 */
final readonly class StaffBooking
{
    /**
     * @param  list<string>  $addonIds
     */
    public function __construct(
        public string $staffId,
        public string $serviceId,
        public array $addonIds,
        public CarbonImmutable $start,
        public ?string $clientId,
        public ?string $clientName,
        public ?string $clientPhoneE164,
        /** Явне підтвердження запису поза робочим часом (арх. 6.1). */
        public bool $outsideHoursConfirmed,
        /** «Повідомити клієнта»: зберігається в історії запису; надсилання — з outbox етапу 2 (арх. 9.2). */
        public bool $notifyClient,
        public ?string $staffNote,
    ) {}
}
