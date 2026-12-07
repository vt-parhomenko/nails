<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Data\TenantStatusChange;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Modules\Tenants\Events\TenantStatusChanged;
use App\Modules\Tenants\Exceptions\TenantNotFound;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Призупинити чи відновити тенант (tenant:suspend|resume, арх. 5.5, 14.7). Міжтенантна операція консолі: працює на
 * pgsql_ops, тож знаходить тенанта за slug чи id незалежно від статусу.
 *
 * Призупинений тенант не знаходиться за slug (tenant_id_by_slug(), публічні сторінки й API — 404), а вхід і API
 * майстра відповідають 403 tenant_suspended (Identity). Дані не змінюються. Той самий статус — нічого не пишеться;
 * інакше action_log tenant.suspend|resume (актор — оператор) і TenantStatusChanged після коміту (purge сторінок).
 */
final readonly class SetTenantStatus
{
    public function __construct(private Dispatcher $events) {}

    /**
     * @param  string  $tenant  slug або id тенанта
     *
     * @throws TenantNotFound
     */
    public function handle(Connection $db, string $tenant, TenantStatus $status): TenantStatusChange
    {
        $query = $db->table('tenants')->lockForUpdate();
        $query = Str::isUuid($tenant) ? $query->where('id', strtolower($tenant)) : $query->where('slug', $tenant);
        $row = $query->first(['id', 'slug', 'status']) ?? throw new TenantNotFound($tenant);

        [$tenantId, $slug] = [(string) $row->id, (string) $row->slug];

        if ($row->status === $status->value) {
            return new TenantStatusChange($tenantId, $slug, $status, changed: false);
        }

        $db->table('tenants')->where('id', $tenantId)->update(['status' => $status->value, 'updated_at' => $db->raw('now()')]);

        ActionLog::record($db, $tenantId, ActorKind::Ops, null, entityType: 'tenant', entityId: $tenantId,
            operation: $status === TenantStatus::Suspended ? 'tenant.suspend' : 'tenant.resume',
            before: ['status' => (string) $row->status], after: ['status' => $status->value]);

        $this->events->dispatch(new TenantStatusChanged($tenantId, $slug, $status));

        return new TenantStatusChange($tenantId, $slug, $status, changed: true);
    }
}
