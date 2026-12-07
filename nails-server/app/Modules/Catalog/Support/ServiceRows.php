<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Enums\AliasSource;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Catalog\Exceptions\ServiceNotFound;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Спільні кроки Actions модуля Catalog над рядками послуг і їхніх зв'язків (арх. 4.3).
 *
 * Працює на з'єднанні й у транзакції викликача; tenant_id у кожному запиті явний, тож поводиться однаково і під
 * nails_app з RLS (API), і під nails_ops без RLS (demo:seed). Блокування: змінювана послуга — FOR UPDATE, послуги,
 * на які вона посилається, — FOR SHARE (паралельне видалення складової чекає й бачить новий склад комбо).
 */
final class ServiceRows
{
    /** Колонки, які показує журнал змін (action_log before/after). */
    public const array COLUMNS = [
        'kind', 'catalog_service_id', 'catalog_category_id', 'name', 'description', 'duration_min', 'price_amount',
        'price_is_from', 'buffer_before_min', 'buffer_after_min', 'is_bookable_online', 'is_active', 'position',
    ];

    /**
     * Жива послуга тенанта під FOR UPDATE.
     *
     * @throws ServiceNotFound
     */
    public static function lock(Connection $db, string $tenantId, string $serviceId): stdClass
    {
        $row = $db->table('services')
            ->where('tenant_id', $tenantId)
            ->where('id', $serviceId)
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first(['id', 'version', ...self::COLUMNS]);

        return $row ?? throw new ServiceNotFound($serviceId);
    }

    /**
     * Значення колонок рядка для журналу: цілі числа й булеві — своїми типами, решта — рядками.
     *
     * @return array<string, string|int|bool|null>
     */
    public static function snapshot(stdClass $row): array
    {
        $values = [];

        foreach (self::COLUMNS as $column) {
            $value = $row->{$column} ?? null;

            $values[$column] = match (true) {
                $value === null, is_bool($value), is_int($value) => $value,
                is_scalar($value) => (string) $value,
                default => null,
            };
        }

        return $values;
    }

    /**
     * Перевіряє послуги, на які посилається зв'язок (склад комбо, додаткові): живі послуги тенанта дозволеного типу,
     * не сама послуга. Блокує їх FOR SHARE. Помилки — за позицією в списку: «поле.індекс».
     *
     * @param  list<string>  $ids
     * @param  Closure(ServiceKind): bool  $kindAllowed
     *
     * @throws ValidationException
     */
    public static function assertLinkable(
        Connection $db,
        string $tenantId,
        array $ids,
        string $field,
        Closure $kindAllowed,
        string $kindMessage,
        ?string $selfId = null,
    ): void {
        if ($ids === []) {
            return;
        }

        $rows = $db->table('services')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $ids)
            ->sharedLock()
            ->get(['id', 'kind', 'deleted_at'])
            ->keyBy('id');

        $errors = [];

        foreach ($ids as $index => $id) {
            $row = $rows->get($id);

            $message = match (true) {
                $id === $selfId => trans('catalog.linked_self'),
                $row === null || $row->deleted_at !== null => trans('catalog.linked_service_missing'),
                ! $kindAllowed(ServiceKind::from((string) $row->kind)) => $kindMessage,
                default => null,
            };

            if (is_string($message)) {
                $errors["{$field}.{$index}"] = $message;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return list<string>
     */
    public static function comboItemIds(Connection $db, string $tenantId, string $comboId): array
    {
        return self::strings($db->table('service_combo_items')
            ->where('tenant_id', $tenantId)
            ->where('combo_service_id', $comboId)
            ->orderBy('position')
            ->orderBy('item_service_id')
            ->pluck('item_service_id')
            ->all());
    }

    /**
     * @return list<string>
     */
    public static function addonIds(Connection $db, string $tenantId, string $serviceId): array
    {
        return self::strings($db->table('service_addons')
            ->where('tenant_id', $tenantId)
            ->where('service_id', $serviceId)
            ->orderBy('position')
            ->orderBy('addon_service_id')
            ->pluck('addon_service_id')
            ->all());
    }

    /**
     * Нормалізовані назви в порядку байтів (sort SORT_STRING): не залежить від правил сортування БД.
     *
     * @return list<string>
     */
    public static function aliases(Connection $db, string $tenantId, string $serviceId): array
    {
        $aliases = self::strings($db->table('service_aliases')
            ->where('tenant_id', $tenantId)
            ->where('service_id', $serviceId)
            ->pluck('alias_normalized')
            ->all());
        sort($aliases, SORT_STRING);

        return $aliases;
    }

    /**
     * @param  list<string>  $itemIds  у порядку показу
     */
    public static function replaceComboItems(Connection $db, string $tenantId, string $comboId, array $itemIds): void
    {
        $db->table('service_combo_items')->where('tenant_id', $tenantId)->where('combo_service_id', $comboId)->delete();
        $db->table('service_combo_items')->insert(array_map(static fn (string $itemId, int $position): array => [
            'tenant_id' => $tenantId,
            'combo_service_id' => $comboId,
            'item_service_id' => $itemId,
            'position' => $position,
        ], $itemIds, array_keys($itemIds)));
    }

    /**
     * @param  list<string>  $addonIds  у порядку показу
     */
    public static function replaceAddons(Connection $db, string $tenantId, string $serviceId, array $addonIds): void
    {
        $db->table('service_addons')->where('tenant_id', $tenantId)->where('service_id', $serviceId)->delete();
        $db->table('service_addons')->insert(array_map(static fn (string $addonId, int $position): array => [
            'tenant_id' => $tenantId,
            'service_id' => $serviceId,
            'addon_service_id' => $addonId,
            'position' => $position,
        ], $addonIds, array_keys($addonIds)));
    }

    /**
     * Замінює розмовні назви: прибрані видаляються, нові додаються як manual, наявні зберігають своє джерело.
     *
     * @param  list<string>  $aliases  уже нормалізовані, без повторів
     */
    public static function replaceAliases(Connection $db, string $tenantId, string $serviceId, array $aliases): void
    {
        $query = $db->table('service_aliases')->where('tenant_id', $tenantId)->where('service_id', $serviceId);

        if ($aliases === []) {
            $query->delete();

            return;
        }

        (clone $query)->whereNotIn('alias_normalized', $aliases)->delete();
        $db->table('service_aliases')->insertOrIgnore(array_map(static fn (string $alias): array => [
            'tenant_id' => $tenantId,
            'service_id' => $serviceId,
            'alias_normalized' => $alias,
            'source' => AliasSource::Manual->value,
        ], $aliases));
    }

    /**
     * Активна позиція довідника в активній категорії (за id або кодом): id, category_id, default_kind.
     * null — позиції немає або її прибрали з довідника (is_active = false, арх. 4.3.1).
     */
    public static function activeCatalogItem(Connection $db, string $column, string $value): ?stdClass
    {
        return $db->table('catalog_services as s')
            ->join('catalog_categories as c', 'c.id', '=', 's.category_id')
            ->where($column === 'code' ? 's.code' : 's.id', $value)
            ->where('s.is_active', true)
            ->where('c.is_active', true)
            ->first(['s.id', 's.category_id', 's.default_kind']);
    }

    public static function categoryIsActive(Connection $db, string $categoryId): bool
    {
        return $db->table('catalog_categories')->where('id', $categoryId)->where('is_active', true)->exists();
    }

    /**
     * Наступна позиція в кінці списку живих послуг тенанта.
     */
    public static function nextPosition(Connection $db, string $tenantId): int
    {
        $max = $db->table('services')->where('tenant_id', $tenantId)->whereNull('deleted_at')->max('position');

        return is_numeric($max) ? (int) $max + 1 : 1;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $values));
    }
}
