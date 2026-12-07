<?php

namespace Tests\Support\Tenancy\Jobs;

use App\Platform\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Tests\Support\Tenancy\Probe;

/**
 * Звичайна тенантна задача: записує, що бачить усередині handle().
 */
final class ProbeTenantJob implements ShouldQueue, TenantJob
{
    use Queueable;

    public function __construct(public ?string $tenant, public string $label) {}

    public function tenantId(): ?string
    {
        return $this->tenant;
    }

    public function handle(): void
    {
        JobProbe::record($this->label, Probe::snapshot());
    }
}
