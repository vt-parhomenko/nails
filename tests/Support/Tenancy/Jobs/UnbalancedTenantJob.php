<?php

namespace Tests\Support\Tenancy\Jobs;

use App\Platform\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Баг: незбалансований beginTransaction() усередині тенантної задачі. TenantDb не комітить таку
 * транзакцію, а відкочує повністю: задача падає, нотатка не зберігається.
 */
final class UnbalancedTenantJob implements ShouldQueue, TenantJob
{
    use Queueable;

    public function __construct(public string $tenant) {}

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(): void
    {
        DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => $this->tenant, 'body' => 'from unbalanced job']);
        DB::connection('pgsql')->beginTransaction();
    }
}
