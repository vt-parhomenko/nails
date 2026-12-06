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
 * Склад комбо (PUT /services/{id}/combo-items, арх. 4.3): замінює список складових цілком, порядок — як у списку.
 *
 * - Лише для комбо; щонайменше дві складові — живі основні чи додаткові послуги тенанта, не саме комбо.
 *   Складові блокуються FOR SHARE: паралельне видалення складової чекає й отримує 409 service_in_use.
 * - Ціну й тривалість комбо це не змінює: вони власні (застосунок лише підставляє суму складових у форму).
 * - Той самий склад — нічого не пишеться. Інакше version++ комбо, action_log (service.combo_items),
 *   calendar_version++ і ServicesChanged після коміту.
 */
final readonly class SetComboItems
{
    public function __construct(private ServiceSideEffects $effects) {}

    /**
     * @param  list<string>  $itemIds
     *
     * @throws ServiceNotFound
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, string $comboId, array $itemIds, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $row = ServiceRows::lock($db, $tenantId, $comboId);

        if ($row->kind !== ServiceKind::Combo->value) {
            throw ValidationException::withMessages(['combo_item_ids' => __('catalog.combo_items_only_for_combo')]);
        }

        if (count($itemIds) < 2) {
            throw ValidationException::withMessages(['combo_item_ids' => __('catalog.combo_items_required')]);
        }

        ServiceRows::assertLinkable($db, $tenantId, $itemIds, 'combo_item_ids',
            static fn (ServiceKind $k): bool => $k->canBeComboItem(), (string) __('catalog.combo_item_kind'), $comboId);

        $before = ServiceRows::comboItemIds($db, $tenantId, $comboId);

        if ($before === $itemIds) {
            return;
        }

        ServiceRows::replaceComboItems($db, $tenantId, $comboId, $itemIds);
        $db->table('services')->where('tenant_id', $tenantId)->where('id', $comboId)
            ->update(['version' => $db->raw('version + 1'), 'updated_at' => $db->raw('now()')]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'service',
            entityId: $comboId,
            operation: 'service.combo_items',
            before: ['combo_item_ids' => $before],
            after: ['combo_item_ids' => $itemIds],
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, [$comboId]);
    }
}
