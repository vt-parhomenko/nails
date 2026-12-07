<?php

namespace App\Modules\Booking\Jobs;

use App\Modules\Booking\Actions\AutocompleteAppointments;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Автозавершення записів одного тенанта (арх. 9.5): задача черги default, яку ставить appointments:autocomplete.
 * RunAsTenant відкриває транзакцію тенанта навколо handle(), тож усі записи пакета завершуються разом.
 */
final class AutocompleteTenantAppointments implements ShouldQueue, TenantJob
{
    use Queueable;

    /**
     * @param  list<string>  $appointmentIds
     */
    public function __construct(public readonly string $tenant, public readonly array $appointmentIds)
    {
        $this->onQueue('default');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(AutocompleteAppointments $autocomplete, DatabaseManager $db): void
    {
        $autocomplete->handle($db->connection(TenantDb::CONNECTION), $this->tenant, $this->appointmentIds, CarbonImmutable::now());
    }
}
