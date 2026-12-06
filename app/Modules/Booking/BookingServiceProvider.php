<?php

namespace App\Modules\Booking;

use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Booking\Support\EloquentStaffAppointments;
use App\Modules\Booking\Support\EloquentStaffOccupancy;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Booking (арх. 3.2): записи. Публікує для інших модулів контракти зайнятості майстра й записів для календаря.
 */
final class BookingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читають дані поточного тенанта (TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(StaffOccupancy::class, EloquentStaffOccupancy::class);
        $this->app->scoped(StaffAppointments::class, EloquentStaffAppointments::class);
    }
}
