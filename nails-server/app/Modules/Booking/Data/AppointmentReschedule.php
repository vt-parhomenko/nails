<?php

namespace App\Modules\Booking\Data;

use App\Modules\Scheduling\Enums\Audience;
use Carbon\CarbonImmutable;

/**
 * Перенесення запису (RescheduleAppointment, арх. 4.6, 6.5): новий початок того самого рядка.
 *
 * - STAFF (майстер, агент майстра): час довільний у робочому часі, поза ним — лише з outsideHoursConfirmed. Можна
 *   заразом змінити майстра ($staffId) і вибір послуг ($serviceId + $addonIds): тоді тривалість, ціна, буфери й
 *   позиції запису — як у нового вибору й майстра; інакше лишаються як були.
 * - CLIENT (сторінка /b/{code}, Mini App — 1.3.3, етап 2): той самий майстер і вибір, новий час — лише серед вікон
 *   клієнта (мінімальний час, горизонт, ущільнення), порахованих без цього запису (exclude_appointment_id, арх. 6.2).
 */
final readonly class AppointmentReschedule
{
    /**
     * @param  list<string>|null  $addonIds  разом із $serviceId; null — вибір не змінюється
     */
    public function __construct(
        public CarbonImmutable $start,
        public Audience $audience = Audience::Staff,
        public ?string $staffId = null,
        public ?string $serviceId = null,
        public ?array $addonIds = null,
        public bool $outsideHoursConfirmed = false,
        public bool $notifyClient = false,
        /** Версія, яку бачив той, хто переносить (If-Match); null — не перевіряти. */
        public ?int $expectedVersion = null,
    ) {}
}
