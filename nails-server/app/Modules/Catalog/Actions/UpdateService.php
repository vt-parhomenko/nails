<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Data\ServiceChanges;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Exceptions\ServiceNotFound;
use App\Modules\Catalog\Support\ServiceRows;
use App\Modules\Catalog\Support\ServiceSideEffects;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Зміна послуги (PATCH /services/{id}, арх. 4.3, 7.4) за семантикою PATCH — однаково для послуги з довідника
 * й кастомної.
 *
 * - Рядок блокується (FOR UPDATE), версія має збігатися з If-Match — інакше VersionConflict (412).
 * - Тип не змінюється (його перевіряє запит). Тривалість — щонайменше 1 хв для основної й комбо.
 * - Довідник: нова позиція має бути активною, категорію тоді визначає довідник; та сама позиція, навіть уже
 *   прибрана з довідника, лишається (наявні послуги з нею працюють далі, арх. 4.3.1). null — відв'язати від
 *   довідника: послуга стає кастомною, категорія лишається, якщо її не змінено. Категорію кастомної послуги
 *   можна змінити на активну категорію довідника або прибрати; послуги з довідника — ні.
 * - Нічого не змінилося — нічого не пишеться: версія та сама, журналу й події немає.
 * - Інакше version++, action_log (service.update з before/after змінених полів), calendar_version++
 *   і ServicesChanged після коміту.
 */
final readonly class UpdateService
{
    public function __construct(private ServiceSideEffects $effects) {}

    /**
     * @throws ServiceNotFound
     * @throws VersionConflict
     * @throws ValidationException
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $serviceId,
        int $expectedVersion,
        ServiceChanges $changes,
        ActorKind $actor,
        ?string $actorId,
        ?string $userId = null,
    ): void {
        $row = ServiceRows::lock($db, $tenantId, $serviceId);

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('service', $expectedVersion, (int) $row->version);
        }

        $before = ServiceRows::snapshot($row);

        if ($changes->has('kind') && $changes->attributes['kind'] !== $before['kind']) {
            throw ValidationException::withMessages(['kind' => __('catalog.kind_immutable')]);
        }

        $after = [...$before, ...array_intersect_key($changes->attributes, $before)];
        $after['kind'] = $before['kind'];
        [$after['catalog_service_id'], $after['catalog_category_id']] = $this->catalogLink($db, $before, $changes);

        $kind = ServiceKind::from((string) $before['kind']);

        if ((int) $after['duration_min'] < $kind->minDurationMin()) {
            throw ValidationException::withMessages(['duration_min' => __('catalog.duration_positive')]);
        }

        $changed = array_keys(array_filter($after, fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        $update = array_intersect_key($after, array_flip($changed));

        $db->table('services')->where('tenant_id', $tenantId)->where('id', $serviceId)->update([
            ...$update,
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
            operation: 'service.update',
            before: array_intersect_key($before, $update),
            after: $update,
            versionAfter: $expectedVersion + 1,
            userId: $userId,
        );

        $this->effects->changed($db, $tenantId, [$serviceId]);
    }

    /**
     * @param  array<string, string|int|bool|null>  $before
     * @return array{?string, ?string} catalog_service_id, catalog_category_id після зміни
     *
     * @throws ValidationException
     */
    private function catalogLink(Connection $db, array $before, ServiceChanges $changes): array
    {
        $catalogId = $before['catalog_service_id'] === null ? null : (string) $before['catalog_service_id'];
        $categoryId = $before['catalog_category_id'] === null ? null : (string) $before['catalog_category_id'];
        $newCategory = $changes->attributes['catalog_category_id'] ?? null;
        $newCategory = $newCategory === null ? null : (string) $newCategory;

        if ($changes->has('catalog_service_id')) {
            $newCatalog = $changes->attributes['catalog_service_id'];
            $newCatalog = $newCatalog === null ? null : (string) $newCatalog;

            if ($newCatalog !== null && $newCatalog !== $catalogId) {
                $item = ServiceRows::activeCatalogItem($db, 'id', $newCatalog)
                    ?? throw ValidationException::withMessages(['catalog_service_id' => __('catalog.catalog_service_unavailable')]);
                $catalogId = (string) $item->id;
                $categoryId = (string) $item->category_id;
            } elseif ($newCatalog === null) {
                $catalogId = null;
            }
        }

        if (! $changes->has('catalog_category_id') || $newCategory === $categoryId) {
            return [$catalogId, $categoryId];
        }

        if ($catalogId !== null) {
            throw ValidationException::withMessages(['catalog_category_id' => __('catalog.category_from_catalog')]);
        }

        if ($newCategory !== null && $newCategory !== $before['catalog_category_id'] && ! ServiceRows::categoryIsActive($db, $newCategory)) {
            throw ValidationException::withMessages(['catalog_category_id' => __('catalog.category_unavailable')]);
        }

        return [null, $newCategory];
    }
}
