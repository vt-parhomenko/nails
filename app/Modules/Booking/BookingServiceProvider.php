<?php

namespace App\Modules\Booking;

use App\Modules\Booking\Console\AutocompleteAppointmentsCommand;
use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Booking\Support\EloquentClientAppointments;
use App\Modules\Booking\Support\EloquentStaffAppointments;
use App\Modules\Booking\Support\EloquentStaffOccupancy;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Booking (арх. 3.2): записи. Публікує для інших модулів контракти зайнятості майстра, записів для календаря
 * й записів клієнтів (видимість клієнтів у студії, 1.2.6);
 * команда планувальника appointments:autocomplete (арх. 9.5, задача 1.2.5).
 */
final class BookingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читають дані поточного тенанта (TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(StaffOccupancy::class, EloquentStaffOccupancy::class);
        $this->app->scoped(StaffAppointments::class, EloquentStaffAppointments::class);
        $this->app->scoped(ClientAppointments::class, EloquentClientAppointments::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([AutocompleteAppointmentsCommand::class]);
        }
    }
}
