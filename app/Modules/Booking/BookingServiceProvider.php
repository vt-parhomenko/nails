<?php

namespace App\Modules\Booking;

use App\Modules\Booking\Console\AutocompleteAppointmentsCommand;
use App\Modules\Booking\Contracts\AppointmentStatistics;
use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Booking\Events\AppointmentChanged;
use App\Modules\Booking\Listeners\PublishCalendarChanged;
use App\Modules\Booking\Support\EloquentAppointmentStatistics;
use App\Modules\Booking\Support\EloquentClientAppointments;
use App\Modules\Booking\Support\EloquentStaffAppointments;
use App\Modules\Booking\Support\EloquentStaffOccupancy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Booking (арх. 3.2): записи. Публікує для інших модулів контракти зайнятості майстра, записів для календаря
 * й записів клієнтів (видимість клієнтів у студії, 1.2.6), агрегати записів для статистики (Reporting, 1.2.10);
 * команда планувальника appointments:autocomplete (арх. 9.5, задача 1.2.5); calendar.changed у realtime після змін
 * записів (арх. 7.7, задача 1.2.11).
 */
final class BookingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читають дані поточного тенанта (TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(StaffOccupancy::class, EloquentStaffOccupancy::class);
        $this->app->scoped(StaffAppointments::class, EloquentStaffAppointments::class);
        $this->app->scoped(ClientAppointments::class, EloquentClientAppointments::class);
        $this->app->scoped(AppointmentStatistics::class, EloquentAppointmentStatistics::class);
    }

    public function boot(): void
    {
        // Після коміту; слухач лише ставить публікацію в чергу (арх. 3.2, 7.7).
        Event::listen(AppointmentChanged::class, PublishCalendarChanged::class);

        if ($this->app->runningInConsole()) {
            $this->commands([AutocompleteAppointmentsCommand::class]);
        }
    }
}
