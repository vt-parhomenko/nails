<?php

namespace App\Modules\Tenants\Data;

/**
 * Зміни майстра з PATCH /api/v1/staff/{id} за семантикою PATCH: є ключ — поле змінюється (null очищає необов'язкове),
 * немає — лишається. Ключі — колонки staff: display_name, bio, color, position, is_bookable, is_active.
 */
final readonly class StaffChanges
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
