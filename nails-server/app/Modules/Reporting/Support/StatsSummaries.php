<?php

namespace App\Modules\Reporting\Support;

use App\Modules\Booking\Contracts\AppointmentStatistics;
use App\Modules\Reporting\Contracts\Statistics;
use App\Modules\Reporting\Data\StatsSummary;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Support\LocalDateRange;

/**
 * Статистика тенанта за період (задача 1.2.10): межі періоду — північ дат у поясі тенанта (LocalDateRange),
 * агрегати — Booking\Contracts\AppointmentStatistics.
 */
final class StatsSummaries implements Statistics
{
    /** Скільки послуг у топі [П]. */
    public const int TOP_SERVICES = 5;

    public function __construct(
        private readonly TenantDirectory $tenants,
        private readonly AppointmentStatistics $appointments,
    ) {}

    public function summary(string $tenantId, LocalDateRange $range, ?string $staffId): ?StatsSummary
    {
        $tenant = $this->tenants->profile($tenantId);

        if ($tenant === null) {
            return null;
        }

        return new StatsSummary(
            range: $range,
            staffId: $staffId,
            timezone: $tenant->timezone,
            currency: $tenant->currency,
            appointments: $this->appointments->summary(
                $range->startsAt($tenant->timezone),
                $range->endsAt($tenant->timezone),
                $staffId,
                self::TOP_SERVICES,
            ),
        );
    }
}
