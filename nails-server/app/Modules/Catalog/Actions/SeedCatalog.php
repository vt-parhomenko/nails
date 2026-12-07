<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Data\CatalogSeedResult;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Platform\Support\Casts\PostgresTextArray;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Наповнення глобального довідника послуг (catalog:seed, арх. 4.3.1). Ідемпотентне:
 *
 * - upsert за code: назви, тип, синоніми, порядок оновлюються, і лише якщо щось справді змінилося;
 * - позиція, якої немає в даних, отримує is_active = false (рядки не видаляються: DELETE відкликано навіть
 *   у nails_ops, а на позиції посилаються послуги тенантів); повернута в дані позиція знову активна;
 * - порядок (position) — порядок у файлі даних: категорії 1, 2, …; послуги — у межах своєї категорії.
 *
 * Пише на з'єднанні викликача в його транзакції: catalog:seed — pgsql_ops (nails_app довідник лише читає).
 */
final class SeedCatalog
{
    /**
     * @param  array{
     *     categories: list<array{code: string, name: string}>,
     *     services: list<array{code: string, category: string, name: string, kind: string, synonyms: list<string>}>,
     *     retired?: list<string>,
     * }  $data  database/seeders/data/catalog_uk.php
     */
    public function handle(Connection $db, array $data): CatalogSeedResult
    {
        $categoryCodes = array_column($data['categories'], 'code');
        $serviceCodes = array_column($data['services'], 'code');

        if (count($categoryCodes) !== count(array_unique($categoryCodes)) || count($serviceCodes) !== count(array_unique($serviceCodes))) {
            throw new InvalidArgumentException('Catalog codes must be unique.');
        }

        [$categoriesInserted, $categoriesUpdated] = $this->upsertCategories($db, $data['categories']);

        /** @var array<string, string> $categoryIds */
        $categoryIds = $db->table('catalog_categories')->whereIn('code', $categoryCodes)->pluck('id', 'code')->all();

        [$servicesInserted, $servicesUpdated] = $this->upsertServices($db, $data['services'], $categoryIds);

        return new CatalogSeedResult(
            categoriesInserted: $categoriesInserted,
            categoriesUpdated: $categoriesUpdated,
            categoriesDeactivated: $this->deactivateMissing($db, 'catalog_categories', $categoryCodes),
            servicesInserted: $servicesInserted,
            servicesUpdated: $servicesUpdated,
            servicesDeactivated: $this->deactivateMissing($db, 'catalog_services', $serviceCodes),
        );
    }

    /**
     * @param  list<array{code: string, name: string}>  $categories
     * @return array{int, int}
     */
    private function upsertCategories(Connection $db, array $categories): array
    {
        $inserted = $updated = 0;

        foreach ($categories as $index => $category) {
            $row = $db->selectOne(<<<'SQL'
                insert into catalog_categories as c (code, name_uk, position, is_active, created_at, updated_at)
                values (?, ?, ?, true, now(), now())
                on conflict (code) do update
                   set name_uk = excluded.name_uk, position = excluded.position, is_active = true, updated_at = now()
                 where (c.name_uk, c.position, c.is_active) is distinct from (excluded.name_uk, excluded.position, true)
                returning (xmax = 0) as inserted
                SQL, [$category['code'], $category['name'], $index + 1]);

            $this->count($row, $inserted, $updated);
        }

        return [$inserted, $updated];
    }

    /**
     * @param  list<array{code: string, category: string, name: string, kind: string, synonyms: list<string>}>  $services
     * @param  array<string, string>  $categoryIds
     * @return array{int, int}
     */
    private function upsertServices(Connection $db, array $services, array $categoryIds): array
    {
        $inserted = $updated = 0;
        $positions = [];

        foreach ($services as $service) {
            $categoryId = $categoryIds[$service['category']]
                ?? throw new InvalidArgumentException("Unknown catalog category [{$service['category']}] of [{$service['code']}].");
            $kind = ServiceKind::from($service['kind']);

            if ($kind === ServiceKind::Combo) {
                throw new InvalidArgumentException('Combos are not part of the catalog (arch 4.3.1).');
            }

            $position = $positions[$service['category']] = ($positions[$service['category']] ?? 0) + 1;

            $row = $db->selectOne(<<<'SQL'
                insert into catalog_services as s
                       (category_id, code, name_uk, default_kind, synonyms, position, is_active, created_at, updated_at)
                values (?, ?, ?, ?, ?::text[], ?, true, now(), now())
                on conflict (code) do update
                   set category_id = excluded.category_id, name_uk = excluded.name_uk, default_kind = excluded.default_kind,
                       synonyms = excluded.synonyms, position = excluded.position, is_active = true, updated_at = now()
                 where (s.category_id, s.name_uk, s.default_kind, s.synonyms, s.position, s.is_active)
                       is distinct from
                       (excluded.category_id, excluded.name_uk, excluded.default_kind, excluded.synonyms, excluded.position, true)
                returning (xmax = 0) as inserted
                SQL, [
                $categoryId,
                $service['code'],
                $service['name'],
                $kind->value,
                PostgresTextArray::format($service['synonyms']),
                $position,
            ]);

            $this->count($row, $inserted, $updated);
        }

        return [$inserted, $updated];
    }

    /**
     * @param  list<string>  $activeCodes
     */
    private function deactivateMissing(Connection $db, string $table, array $activeCodes): int
    {
        return $db->table($table)
            ->where('is_active', true)
            ->whereRaw('code <> all (?::text[])', [PostgresTextArray::format($activeCodes)])
            ->update(['is_active' => false, 'updated_at' => $db->raw('now()')]);
    }

    /**
     * Рядок повертається лише для вставленої або зміненої позиції; незмінена — без рядка.
     */
    private function count(mixed $row, int &$inserted, int &$updated): void
    {
        if (! is_object($row)) {
            return;
        }

        if ($row->inserted ?? false) {
            $inserted++;
        } else {
            $updated++;
        }
    }
}
