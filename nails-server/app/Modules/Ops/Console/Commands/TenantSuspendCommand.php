<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Tenants\Actions\SetTenantStatus;
use App\Modules\Tenants\Data\TenantStatusChange;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Modules\Tenants\Exceptions\TenantNotFound;
use App\Platform\Tenancy\OpsDb;
use Illuminate\Database\Connection;

/**
 * tenant:suspend (арх. 5.5, 14.7, задача 1.2.9): призупинити тенант. Міжтенантна команда на pgsql_ops: публічні
 * сторінки й API тенанта — 404, вхід і API майстра — 403 tenant_suspended; дані лишаються. Відновлює tenant:resume.
 *
 *   docker compose run --rm ops tenant:suspend olena-nails
 */
final class TenantSuspendCommand extends OperatorCommand
{
    protected $signature = 'tenant:suspend {tenant : slug або id тенанта}';

    protected $description = 'Призупинити тенант: сторінки й застосунок недоступні, дані лишаються';

    public function handle(OpsDb $opsDb, SetTenantStatus $set): int
    {
        return self::apply($this, $opsDb, $set, TenantStatus::Suspended);
    }

    /**
     * Спільне для tenant:suspend і tenant:resume.
     */
    public static function apply(OperatorCommand $command, OpsDb $opsDb, SetTenantStatus $set, TenantStatus $status): int
    {
        $tenant = trim((string) $command->argument('tenant'));

        try {
            /** @var TenantStatusChange $result */
            $result = $opsDb->run(fn (Connection $db): TenantStatusChange => $set->handle($db, $tenant, $status));
        } catch (TenantNotFound) {
            $command->components->error(__('ops.tenant_not_found', ['tenant' => $tenant]));

            return self::FAILURE;
        }

        $key = $status === TenantStatus::Suspended ? 'suspended' : 'resumed';
        $command->components->info(__($result->changed ? "ops.tenant_status.{$key}" : "ops.tenant_status.already_{$key}", ['slug' => $result->slug]));

        return self::SUCCESS;
    }
}
