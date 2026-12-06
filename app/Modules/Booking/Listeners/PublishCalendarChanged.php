<?php

namespace App\Modules\Booking\Listeners;

use App\Modules\Booking\Events\AppointmentChanged;
use App\Platform\Realtime\CalendarChanged;
use App\Platform\Realtime\PublishRealtimeUpdate;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Зміна запису → calendar.changed {from, to} у топіки зачеплених майстрів (арх. 7.7, задача 1.2.11): для перенесення —
 * обидва майстри, from/to — крайні дати (стара й нова). Подія приходить після коміту; слухач синхронний (арх. 3.2) і лише
 * ставить публікацію в чергу, тож збій хаба не впливає на відповідь API.
 */
final readonly class PublishCalendarChanged
{
    public function __construct(
        private Dispatcher $bus,
        private CalendarChanged $calendarChanged,
    ) {}

    public function handle(AppointmentChanged $event): void
    {
        if ($event->staffIds === [] || $event->dates === []) {
            return;
        }

        $dates = $event->dates;
        sort($dates);

        $this->bus->dispatch(new PublishRealtimeUpdate(
            $this->calendarChanged->update($event->tenantId, $event->staffIds, $dates[0], $dates[count($dates) - 1]),
        ));
    }
}
