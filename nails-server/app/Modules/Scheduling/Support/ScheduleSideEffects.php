<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Events\ScheduleChanged;
use App\Modules\Tenants\Actions\BumpCalendarVersion;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Що робить кожна мутація розкладу наприкінці своєї транзакції (арх. 3.2, 6.5): calendar_version++ у тій самій
 * транзакції (версія й дані комітяться разом) і подія ScheduleChanged після коміту. Slug береться тут, у транзакції:
 * після коміту контексту тенанта в БД уже немає.
 */
final readonly class ScheduleSideEffects
{
    public function __construct(
        private BumpCalendarVersion $calendarVersion,
        private TenantDirectory $tenants,
        private Dispatcher $events,
    ) {}

    public function changed(Connection $db, string $tenantId, string $staffId, string $fromDate, ?string $toDate): void
    {
        $this->calendarVersion->handle($db, $tenantId);

        $profile = $this->tenants->profile($tenantId)
            ?? throw new LogicException('The tenant is not visible in the current transaction.');

        $this->events->dispatch(new ScheduleChanged($tenantId, $profile->slug, $staffId, $fromDate, $toDate));
    }
}
