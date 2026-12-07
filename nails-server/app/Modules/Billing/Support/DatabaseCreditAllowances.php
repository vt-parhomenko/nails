<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Contracts\CreditAllowances;
use App\Modules\Billing\Data\CreditAllowance;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

final readonly class DatabaseCreditAllowances implements CreditAllowances
{
    public function __construct(private DatabaseManager $db) {}

    public function current(string $tenantId): ?CreditAllowance
    {
        return AllowanceRows::current($this->db->connection(TenantDb::CONNECTION), $tenantId, CarbonImmutable::now());
    }
}
