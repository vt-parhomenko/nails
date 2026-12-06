<?php

namespace App\Modules\Scheduling;

use App\Modules\Scheduling\Availability\AvailabilityEngine;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Support\EloquentBookingRules;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Scheduling (арх. 3.2): розклад, правила запису, вільні вікна. Публікує для інших модулів контракти
 * Availability (рушій вікон) і BookingRules (задача 1.1.6).
 */
final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читають дані поточного тенанта (RLS, TenantScope), тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(Availability::class, AvailabilityEngine::class);
        $this->app->scoped(BookingRules::class, EloquentBookingRules::class);
    }
}
