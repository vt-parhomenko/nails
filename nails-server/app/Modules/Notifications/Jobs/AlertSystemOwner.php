<?php

namespace App\Modules\Notifications\Jobs;

use App\Modules\Notifications\Support\OwnerAlerts;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Алерт власнику системи про тенанта (арх. 9.3: пороги кредитів, денний ліміт AI): тема й текст — рядки
 * notifications.owner.{$key}_subject / _body з параметрами; slug тенанта задача читає в його транзакції.
 */
final class AlertSystemOwner implements ShouldQueue, TenantJob
{
    use Queueable;

    /**
     * @param  array<string, scalar>  $params
     */
    public function __construct(public readonly string $tenant, public readonly string $key, public readonly array $params)
    {
        $this->onQueue('notifications');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(TenantDirectory $tenants, OwnerAlerts $alerts): void
    {
        $params = $this->params + ['tenant' => $this->tenant, 'slug' => $tenants->profile($this->tenant)->slug ?? $this->tenant];

        $alerts->send(
            (string) __("notifications.owner.{$this->key}_subject", $params),
            (string) __("notifications.owner.{$this->key}_body", $params),
        );
    }
}
