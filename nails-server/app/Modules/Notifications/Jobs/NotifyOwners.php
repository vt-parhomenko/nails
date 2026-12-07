<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Actions\NotifyTenantOwners;
use App\Modules\Notifications\Data\StaffNotice;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Сповіщення власниці тенанта задачею черги notifications (слухач доменної події лише ставить її, арх. 3.2).
 */
final class NotifyOwners implements ShouldQueue, TenantJob
{
    use Queueable;

    public function __construct(public readonly string $tenant, public readonly StaffNotice $notice)
    {
        $this->onQueue('notifications');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(NotifyTenantOwners $notify, DatabaseManager $db): void
    {
        $notify->handle($db->connection(TenantDb::CONNECTION), $this->tenant, $this->notice);
    }
}
