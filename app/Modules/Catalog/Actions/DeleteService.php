<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Exceptions\ServiceNotFound;
use App\Modules\Catalog\Exceptions\ServiceUsedInCombos;
use App\Modules\Catalog\Support\ServiceRows;
use App\Modules\Catalog\Support\ServiceSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;

/**
 * Видалення послуги (DELETE /services/{id}, арх. 4.0, 4.3): м'яке (deleted_at), бо на послугу посилаються записи.
 *
 * - Послуга, що входить до живого комбо, не видаляється: ServiceUsedInCombos (409 service_in_use) — склад комбо
 *   змінює майстер, а не сервер мовчки. Паралельна зміна складу (SetComboItems) тримає складові FOR SHARE, тож
 *   видалення чекає її й бачить новий склад.
 * - Зв'язки самої послуги прибираються: склад (якщо це комбо), додаткові в обидва боки, перевизначення майстрів,
 *   розмовні назви — їх уже ніхто не має знаходити.
 * - action_log (service.delete зі станом до видалення), calendar_version++ і ServicesChanged після коміту.
 */
final readonly class DeleteService
{
    public function __construct(private ServiceSideEffects $effects) {}

    /**
     * @throws ServiceNotFound
     * @throws ServiceUsedInCombos
     */
    public function handle(Connection $db, string $tenantId, string $serviceId, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $row = ServiceRows::lock($db, $tenantId, $serviceId);

        /** @var array<string, string> $combos */
        $combos = $db->table('service_combo_items as i')
            ->join('services as s', fn ($join) => $join->on('s.tenant_id', '=', 'i.tenant_id')->on('s.id', '=', 'i.combo_service_id'))
            ->where('i.tenant_id', $tenantId)
            ->where('i.item_service_id', $serviceId)
            ->whereNull('s.deleted_at')
            ->orderBy('s.position')
            ->orderBy('s.name')
            ->pluck('s.name', 's.id')
            ->all();

        if ($combos !== []) {
            throw new ServiceUsedInCombos($combos);
        }

        $before = [
            ...ServiceRows::snapshot($row),
            'combo_item_ids' => ServiceRows::comboItemIds($db, $tenantId, $serviceId),
            'addon_ids' => ServiceRows::addonIds($db, $tenantId, $serviceId),
            'aliases' => ServiceRows::aliases($db, $tenantId, $serviceId),
        ];

        $db->table('service_combo_items')->where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->where('combo_service_id', $serviceId)->orWhere('item_service_id', $serviceId))
            ->delete();
        $db->table('service_addons')->where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->where('service_id', $serviceId)->orWhere('addon_service_id', $serviceId))
            ->delete();
        $db->table('staff_services')->where('tenant_id', $tenantId)->where('service_id', $serviceId)->delete();
        $db->table('service_aliases')->where('tenant_id', $tenantId)->where('service_id', $serviceId)->delete();

        $db->table('services')->where('tenant_id', $tenantId)->where('id', $serviceId)->update([
            'deleted_at' => $db->raw('now()'),
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'service',
            entityId: $serviceId,
            operation: 'service.delete',
            before: $before,
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, [$serviceId]);
    }
}
