<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Data\NewService;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Support\AliasNormalizer;
use App\Modules\Catalog\Support\ServiceRows;
use App\Modules\Catalog\Support\ServiceSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Нова послуга тенанта (POST /services, demo:seed; арх. 4.3, 4.3.1).
 *
 * - З довідника: позиція має бути активною; сервер сам заповнює catalog_service_id і catalog_category_id
 *   (категорію визначає довідник). Кастомна: catalog_service_id = NULL, категорія — активна категорія довідника
 *   або NULL (група «Інше»). Назву, ціну й тривалість майстер задає сам в обох випадках.
 * - Тип: заданий або тип-підказка позиції довідника, для кастомної — main. Комбо — щонайменше з двох основних чи
 *   додаткових послуг; додаткові можна прив'язати лише до основної чи комбо.
 * - Нова послуга вмикається всім майстрам: staff_services зберігає лише перевизначення (арх. 4.3).
 * - action_log (service.create), calendar_version++ і ServicesChanged після коміту (ServiceSideEffects).
 *
 * Працює на з'єднанні й у транзакції викликача: під nails_app — у транзакції тенанта запиту (tenant.token), де RLS
 * перевіряє tenant_id; demo:seed — у транзакції pgsql_ops разом зі створенням тенанта (демо з'являється атомарно).
 */
final readonly class CreateService
{
    public function __construct(private ServiceSideEffects $effects) {}

    /**
     * @return string id нової послуги
     *
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        NewService $data,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): string {
        [$catalogServiceId, $categoryId, $hintKind] = $this->catalogLink($db, $data);
        $kind = $data->kind ?? $hintKind ?? ServiceKind::Main;

        $this->assertComposition($kind, $data);

        if ($data->durationMin < $kind->minDurationMin()) {
            throw ValidationException::withMessages(['duration_min' => __('catalog.duration_positive')]);
        }

        ServiceRows::assertLinkable($db, $tenantId, $data->comboItemIds, 'combo_item_ids',
            static fn (ServiceKind $k): bool => $k->canBeComboItem(), (string) __('catalog.combo_item_kind'));
        ServiceRows::assertLinkable($db, $tenantId, $data->addonIds, 'addon_ids',
            static fn (ServiceKind $k): bool => $k === ServiceKind::Addon, (string) __('catalog.addon_kind'));
        $aliases = AliasNormalizer::validated($data->aliases);

        $id = (string) Str::uuid7();
        $row = [
            'kind' => $kind->value,
            'catalog_service_id' => $catalogServiceId,
            'catalog_category_id' => $categoryId,
            'name' => $data->name,
            'description' => $data->description,
            'duration_min' => $data->durationMin,
            'price_amount' => $data->priceAmount,
            'price_is_from' => $data->priceIsFrom,
            'buffer_before_min' => $data->bufferBeforeMin,
            'buffer_after_min' => $data->bufferAfterMin,
            'is_bookable_online' => $data->isBookableOnline,
            'is_active' => $data->isActive,
            'position' => $data->position ?? ServiceRows::nextPosition($db, $tenantId),
        ];

        $db->table('services')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            ...$row,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        ServiceRows::replaceComboItems($db, $tenantId, $id, $data->comboItemIds);
        ServiceRows::replaceAddons($db, $tenantId, $id, $data->addonIds);
        ServiceRows::replaceAliases($db, $tenantId, $id, $aliases);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'service',
            entityId: $id,
            operation: 'service.create',
            after: [
                ...$row,
                'combo_item_ids' => $data->comboItemIds,
                'addon_ids' => $data->addonIds,
                'aliases' => $aliases,
            ],
            versionAfter: 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, [$id]);

        return $id;
    }

    /**
     * Позиція довідника (за id з API або за кодом з demo:seed) чи категорія кастомної послуги.
     *
     * @return array{?string, ?string, ?ServiceKind} catalog_service_id, catalog_category_id, тип-підказка
     *
     * @throws ValidationException
     */
    private function catalogLink(Connection $db, NewService $data): array
    {
        if ($data->catalogServiceId === null && $data->catalogCode === null) {
            if ($data->categoryId !== null && ! ServiceRows::categoryIsActive($db, $data->categoryId)) {
                throw ValidationException::withMessages(['catalog_category_id' => __('catalog.category_unavailable')]);
            }

            return [null, $data->categoryId, null];
        }

        $item = $data->catalogServiceId !== null
            ? ServiceRows::activeCatalogItem($db, 'id', $data->catalogServiceId)
            : ServiceRows::activeCatalogItem($db, 'code', (string) $data->catalogCode);

        if ($item === null) {
            throw ValidationException::withMessages(['catalog_service_id' => __('catalog.catalog_service_unavailable')]);
        }

        if ($data->categoryId !== null && $data->categoryId !== $item->category_id) {
            throw ValidationException::withMessages(['catalog_category_id' => __('catalog.category_from_catalog')]);
        }

        return [(string) $item->id, (string) $item->category_id, ServiceKind::from((string) $item->default_kind)];
    }

    /**
     * @throws ValidationException
     */
    private function assertComposition(ServiceKind $kind, NewService $data): void
    {
        if ($kind !== ServiceKind::Combo && $data->comboItemIds !== []) {
            throw ValidationException::withMessages(['combo_item_ids' => __('catalog.combo_items_only_for_combo')]);
        }

        if ($kind === ServiceKind::Combo && count($data->comboItemIds) < 2) {
            throw ValidationException::withMessages(['combo_item_ids' => __('catalog.combo_items_required')]);
        }

        if (! $kind->acceptsAddons() && $data->addonIds !== []) {
            throw ValidationException::withMessages(['addon_ids' => __('catalog.addons_not_for_addon')]);
        }
    }
}
