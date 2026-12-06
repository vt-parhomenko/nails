<?php

namespace Tests\Support\Tenancy\Jobs;

use App\Platform\Tenancy\Jobs\ManualTenantTransactions;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Tests\Support\Tenancy\Probe;

/**
 * Задача з зовнішніми викликами: лише контекст тенанта, БД — короткими блоками TenantDb::run().
 */
#[ManualTenantTransactions]
final class ManualProbeJob implements ShouldQueue, TenantJob
{
    use Queueable;

    public function __construct(public string $tenant) {}

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(TenantDb $db): void
    {
        JobProbe::record('manual-outside', Probe::snapshot());
        JobProbe::record('manual-inside', $db->run($this->tenant, fn () => Probe::snapshot()));
    }
}
