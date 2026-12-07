<?php

namespace App\Modules\Booking\Jobs;

use App\Modules\Booking\Actions\FlagOverduePendingAppointments;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Нагадування майстрам одного тенанта про записи, що понад 2 год чекають рішення (арх. 9.5): задача черги default,
 * яку ставить appointments:autocomplete.
 */
final class FlagTenantOverduePending implements ShouldQueue, TenantJob
{
    use Queueable;

    /**
     * @param  list<string>  $appointmentIds
     */
    public function __construct(public readonly string $tenant, public readonly array $appointmentIds)
    {
        $this->onQueue('default');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(FlagOverduePendingAppointments $flag, DatabaseManager $db): void
    {
        $flag->handle($db->connection(TenantDb::CONNECTION), $this->tenant, $this->appointmentIds, CarbonImmutable::now());
    }
}
