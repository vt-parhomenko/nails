<?php

namespace App\Modules\Catalog\Data;

/**
 * Зміни послуги з PATCH /services/{id} (арх. 7.4) за семантикою PATCH: є ключ — поле змінюється (null очищає
 * необов'язкове), немає — лишається. Ключі — колонки services: name, description, catalog_service_id,
 * catalog_category_id, duration_min, price_amount, price_is_from, buffer_before_min, buffer_after_min,
 * is_bookable_online, is_active, position. Тип (kind) після створення не змінюється.
 */
final readonly class ServiceChanges
{
    /**
     * @param  array<string, string|int|bool|null>  $attributes
     */
    public function __construct(
        public array $attributes = [],
    ) {}

    public function has(string $column): bool
    {
        return array_key_exists($column, $this->attributes);
    }
}
