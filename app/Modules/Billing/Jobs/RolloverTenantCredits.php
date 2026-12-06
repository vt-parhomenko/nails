<?php

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Actions\RolloverCreditPeriod;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Перехід тенанта в новий період (credits:rollover, арх. 9.5): задача черги default у транзакції тенанта (RunAsTenant).
 */
final class RolloverTenantCredits implements ShouldQueue, TenantJob
{
    use Queueable;

    public function __construct(public readonly string $tenant)
    {
        $this->onQueue('default');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(RolloverCreditPeriod $rollover, DatabaseManager $db): void
    {
        $rollover->handle($db->connection(TenantDb::CONNECTION), $this->tenant, CarbonImmutable::now());
    }
}
