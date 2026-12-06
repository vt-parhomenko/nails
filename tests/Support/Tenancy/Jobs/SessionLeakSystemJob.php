<?php

namespace Tests\Support\Tenancy\Jobs;

use App\Platform\Tenancy\Jobs\SystemJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Баг: тенант поставлено на рівні сесії (set_config(..., false)) в обхід TenantDb.
 */
#[SystemJob]
final class SessionLeakSystemJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $tenant) {}

    public function handle(): void
    {
        DB::connection('pgsql')->selectOne("select set_config('app.tenant_id', ?, false)", [$this->tenant]);
    }
}
