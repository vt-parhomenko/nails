<?php

namespace App\Modules\Scheduling\Listeners;

use App\Modules\Scheduling\Events\ScheduleChanged;
use App\Platform\Realtime\CalendarChanged;
use App\Platform\Realtime\PublishRealtimeUpdate;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Зміна розкладу майстра → calendar.changed {from, to} у його топік (арх. 7.7, задача 1.2.11): виняток — його дати,
 * нова версія тижневого шаблону — від дати початку безстроково (to = null). Подія приходить після коміту; слухач
 * синхронний (арх. 3.2) і лише ставить публікацію в чергу.
 */
final readonly class PublishCalendarChanged
{
    public function __construct(
        private Dispatcher $bus,
        private CalendarChanged $calendarChanged,
    ) {}

    public function handle(ScheduleChanged $event): void
    {
        $this->bus->dispatch(new PublishRealtimeUpdate(
            $this->calendarChanged->update($event->tenantId, [$event->staffId], $event->fromDate, $event->toDate),
        ));
    }
}
