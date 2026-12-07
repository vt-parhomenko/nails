<?php

namespace App\Modules\Reporting;

use App\Modules\Reporting\Contracts\Statistics;
use App\Modules\Reporting\Support\StatsSummaries;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Reporting (арх. 3.2): статистика записів і виручки (GET /stats/summary, задача 1.2.10). Публікує контракт
 * Statistics (інструмент get_stats агента, 1.5). Власних таблиць немає: агрегати дає модуль Booking.
 */
final class ReportingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Читає дані поточного тенанта через контракти Booking і Tenants, тож scoped (арх. 3.2, правило 6).
        $this->app->scoped(Statistics::class, StatsSummaries::class);
    }
}
