<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Events\BookingRulesChanged;
use App\Modules\Tenants\Actions\BumpCalendarVersion;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Що робить кожна зміна правил запису наприкінці своєї транзакції (арх. 3.2, 6.5): calendar_version++ у тій самій
 * транзакції й подія BookingRulesChanged після коміту (purge сторінок). Slug береться тут, у транзакції.
 */
final readonly class BookingRulesSideEffects
{
    public function __construct(
        private BumpCalendarVersion $calendarVersion,
        private TenantDirectory $tenants,
        private Dispatcher $events,
    ) {}

    public function changed(Connection $db, string $tenantId): void
    {
        $this->calendarVersion->handle($db, $tenantId);

        $profile = $this->tenants->profile($tenantId)
            ?? throw new LogicException('The tenant is not visible in the current transaction.');

        $this->events->dispatch(new BookingRulesChanged($tenantId, $profile->slug));
    }
}
