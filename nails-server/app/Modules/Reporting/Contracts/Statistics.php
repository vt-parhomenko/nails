<?php

namespace App\Modules\Reporting\Contracts;

use App\Modules\Reporting\Data\StatsSummary;
use App\Platform\Support\LocalDateRange;

/**
 * Статистика записів і виручки для інших модулів (інструмент get_stats агента, арх. 8.5.3) і API майстра
 * (GET /stats/summary, арх. 7.4, задача 1.2.10). Викликається в транзакції тенанта. Хто що бачить у студії,
 * вирішує викликач (Reporting\Policies\StatsPolicy, Member::staffScope()).
 */
interface Statistics
{
    /**
     * Підсумок записів тенанта, що починаються в період (включні дати в поясі тенанта), майстра $staffId або всіх
     * майстрів (null). null — тенанта не видно.
     */
    public function summary(string $tenantId, LocalDateRange $range, ?string $staffId): ?StatsSummary;
}
