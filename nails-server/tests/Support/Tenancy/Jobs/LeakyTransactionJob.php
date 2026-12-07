<?php

namespace Tests\Support\Tenancy\Jobs;

use App\Platform\Tenancy\Jobs\SystemJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenancy\Probe;

/**
 * Баг: код в обхід TenantDb відкриває транзакцію, ставить у ній тенанта й не закриває її.
 */
#[SystemJob]
final class LeakyTransactionJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $tenant) {}

    public function handle(): void
    {
        DB::connection('pgsql')->beginTransaction();
        DB::connection('pgsql')->selectOne("select set_config('app.tenant_id', ?, true)", [$this->tenant]);

        JobProbe::record('leaky', Probe::snapshot());
    }
}
