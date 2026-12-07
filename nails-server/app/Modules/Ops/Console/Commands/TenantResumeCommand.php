<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Tenants\Actions\SetTenantStatus;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Platform\Tenancy\OpsDb;

/**
 * tenant:resume (арх. 5.5, 14.7, задача 1.2.9): відновити призупинений тенант. Міжтенантна команда на pgsql_ops.
 *
 *   docker compose run --rm ops tenant:resume olena-nails
 */
final class TenantResumeCommand extends OperatorCommand
{
    protected $signature = 'tenant:resume {tenant : slug або id тенанта}';

    protected $description = 'Відновити призупинений тенант';

    public function handle(OpsDb $opsDb, SetTenantStatus $set): int
    {
        return TenantSuspendCommand::apply($this, $opsDb, $set, TenantStatus::Active);
    }
}
