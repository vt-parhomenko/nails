<?php

namespace App\Modules\Booking\Events;

use App\Modules\Booking\Enums\AppointmentEventType;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Запис створено чи змінено (арх. 3.2: AppointmentBooked / Confirmed / Declined / Cancelled / Rescheduled / Restored —
 * одна подія з видом зміни $type, задача 1.2.5). Після коміту; calendar_version++ робить сама Action у своїй
 * транзакції (арх. 6.5).
 *
 * Підписники з'являться з realtime (calendar.changed {from, to} у топіки майстрів $staffIds, 1.2.11) і push майстру
 * (запис чи скасування клієнтом, 1.4.6); outbox клієнту (етап 2) пише сама Action, а не слухач.
 */
final readonly class AppointmentChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  list<string>  $staffIds  майстри, чий календар змінився (перенесення на іншого майстра — обидва)
     * @param  list<string>  $dates  зачеплені локальні дати Y-m-d за зростанням (перенесення — стара й нова)
     */
    public function __construct(
        public string $tenantId,
        public string $appointmentId,
        public AppointmentEventType $type,
        public ActorKind $actor,
        public array $staffIds,
        public array $dates,
    ) {}
}
