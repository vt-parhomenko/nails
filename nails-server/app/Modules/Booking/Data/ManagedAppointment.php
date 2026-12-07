<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Tenants\Data\PublicContacts;
use Carbon\CarbonImmutable;

/**
 * Запис, як його бачить клієнт за посиланням /b/{code} (арх. 11.5; задача 1.3.3): що, коли, у кого й скільки, статус
 * і що з ним можна зробити онлайн. Імені й телефону клієнта тут немає: посилання пересилають, а сторінці вони не потрібні.
 */
final readonly class ManagedAppointment
{
    /**
     * @param  list<array{id: string, name: string}>  $addons
     */
    public function __construct(
        public string $id,
        public string $publicId,
        public string $clientId,
        public AppointmentStatus $status,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public string $serviceId,
        public string $serviceName,
        public array $addons,
        public string $staffId,
        /** null — майстра вже немає (видалено). */
        public ?string $staffName,
        public int $durationMin,
        public int $priceAmount,
        public string $tenantName,
        public string $tenantSlug,
        /** Студія: на сторінці видно майстра. */
        public bool $isStudio,
        public string $timezone,
        public string $currency,
        public PublicContacts $contacts,
        /**
         * Скасувати чи перенести онлайн: запис активний (pending, confirmed) і ще не почався. Після початку — лише через
         * майстра (арх. 17, припущення задачі 1.3.3).
         */
        public bool $canChange,
    ) {}
}
