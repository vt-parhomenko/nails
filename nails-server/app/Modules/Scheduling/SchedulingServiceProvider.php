<?php

namespace App\Modules\Scheduling;

use App\Modules\Scheduling\Availability\AvailabilityEngine;
use App\Modules\Scheduling\Availability\BookingTargetResolver;
use App\Modules\Scheduling\Availability\StaffCalendar;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Events\ScheduleChanged;
use App\Modules\Scheduling\Listeners\PublishCalendarChanged;
use App\Modules\Scheduling\Support\EloquentBookingRules;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Scheduling (арх. 3.2): розклад, правила запису, вільні вікна. Публікує для інших модулів контракти
 * Availability (рушій вікон), BookingTargets (перевірка вибору послуг і майстра) і BookingRules; calendar.changed
 * у realtime після змін розкладу (арх. 7.7, задача 1.2.11).
 */
final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читають дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(Availability::class, AvailabilityEngine::class);
        $this->app->scoped(BookingTargets::class, BookingTargetResolver::class);
        $this->app->scoped(BookingRules::class, EloquentBookingRules::class);
        $this->app->scoped(StaffCalendars::class, StaffCalendar::class);
    }

    public function boot(): void
    {
        // Після коміту; слухач лише ставить публікацію в чергу (арх. 3.2, 7.7).
        Event::listen(ScheduleChanged::class, PublishCalendarChanged::class);
    }
}
