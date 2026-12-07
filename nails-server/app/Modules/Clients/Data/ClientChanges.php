<?php

namespace App\Modules\Clients\Data;

/**
 * Зміни клієнта з PATCH /api/v1/clients/{id} за семантикою PATCH: є ключ — поле змінюється (null очищає
 * необов'язкове), немає — лишається. Ключі — колонки clients: display_name, phone_e164, notes.
 */
final readonly class ClientChanges
{
    /**
     * @param  array<string, string|null>  $attributes
     */
    public function __construct(
        public array $attributes = [],
    ) {}

    public function has(string $column): bool
    {
        return array_key_exists($column, $this->attributes);
    }
}
