<?php

namespace App\Modules\Ops\Console\Commands;

use App\Modules\Clients\Actions\EraseClient;
use App\Modules\Clients\Data\ErasedClient;
use App\Modules\Clients\Exceptions\ClientNotErasable;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Ops\Console\OperatorCommand;
use App\Modules\Ops\Support\TenantArgument;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * client:erase (арх. 9.6, 14.7, 15.2): стирання ПД клієнта на його запит. Тенантна команда: працює під nails_app
 * у TenantDb::run() тенанта, тобто з RLS (арх. 5.5); append-only журнали чистить scrub_client_pii().
 *
 *   docker compose run --rm ops client:erase olena-nails 0193a1b2-…
 */
final class ClientEraseCommand extends OperatorCommand
{
    protected $signature = 'client:erase
        {tenant : slug або id тенанта}
        {client : id клієнта (з картки клієнта в застосунку)}';

    protected $description = 'Стерти персональні дані клієнта на його запит';

    public function handle(TenantArgument $tenants, TenantDb $tenantDb, EraseClient $erase): int
    {
        $tenantId = $tenants->resolve((string) $this->argument('tenant'));
        $clientId = strtolower((string) $this->argument('client'));

        if ($tenantId === null) {
            $this->components->error(__('ops.tenant_not_found', ['tenant' => $this->argument('tenant')]));

            return self::FAILURE;
        }

        if (! Str::isUuid($clientId)) {
            $this->components->error(__('ops.client_erase.not_found', ['client' => $clientId]));

            return self::FAILURE;
        }

        try {
            /** @var ErasedClient $erased */
            $erased = $tenantDb->run($tenantId, fn (Connection $db): ErasedClient => $erase->handle($db, $tenantId, $clientId, ActorKind::Ops));
        } catch (ClientNotFound) {
            $this->components->error(__('ops.client_erase.not_found', ['client' => $clientId]));

            return self::FAILURE;
        } catch (ClientNotErasable $e) {
            $this->components->error(__('ops.client_erase.merged', ['into' => $e->mergedIntoId]));

            return self::FAILURE;
        }

        $this->components->info(__('ops.client_erase.done', ['clients' => count($erased->clientIds), 'appointments' => $erased->appointments]));

        return self::SUCCESS;
    }
}
