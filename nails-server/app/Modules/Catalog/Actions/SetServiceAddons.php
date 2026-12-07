<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Exceptions\ServiceNotFound;
use App\Modules\Catalog\Support\ServiceRows;
use App\Modules\Catalog\Support\ServiceSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Додаткові послуги до основної чи комбо (PUT /services/{id}/addons, арх. 4.3, 6.1): замінює список цілком,
 * порядок — як у списку; порожній список прибирає всі.
 *
 * - Лише для основної послуги й комбо; у списку — живі додаткові послуги тенанта (блокуються FOR SHARE).
 * - Той самий список — нічого не пишеться. Інакше version++ послуги, action_log (service.addons),
 *   calendar_version++ (вибір додаткових змінює тривалість запису) і ServicesChanged після коміту.
 */
final readonly class SetServiceAddons
{
    public function __construct(private ServiceSideEffects $effects) {}

    /**
     * @param  list<string>  $addonIds
     *
     * @throws ServiceNotFound
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, string $serviceId, array $addonIds, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $row = ServiceRows::lock($db, $tenantId, $serviceId);

        if (! ServiceKind::from((string) $row->kind)->acceptsAddons()) {
            throw ValidationException::withMessages(['addon_ids' => __('catalog.addons_not_for_addon')]);
        }

        ServiceRows::assertLinkable($db, $tenantId, $addonIds, 'addon_ids',
            static fn (ServiceKind $k): bool => $k === ServiceKind::Addon, (string) __('catalog.addon_kind'), $serviceId);

        $before = ServiceRows::addonIds($db, $tenantId, $serviceId);

        if ($before === $addonIds) {
            return;
        }

        ServiceRows::replaceAddons($db, $tenantId, $serviceId, $addonIds);
        $db->table('services')->where('tenant_id', $tenantId)->where('id', $serviceId)
            ->update(['version' => $db->raw('version + 1'), 'updated_at' => $db->raw('now()')]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'service',
            entityId: $serviceId,
            operation: 'service.addons',
            before: ['addon_ids' => $before],
            after: ['addon_ids' => $addonIds],
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, [$serviceId]);
    }
}
