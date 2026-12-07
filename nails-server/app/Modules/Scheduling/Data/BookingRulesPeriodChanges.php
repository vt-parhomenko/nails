<?php

namespace App\Modules\Scheduling\Data;

/**
 * Новий період правил запису або зміни періоду (POST і PATCH /booking-rules/periods) за семантикою PATCH: є ключ —
 * поле задається (null у правилі — «як у загальних правилах», у date_to — безстроково), немає — лишається як було
 * (для нового періоду — null). Ключі — date_from, date_to і BookingRuleFields::PERIOD.
 */
final readonly class BookingRulesPeriodChanges
{
    /**
     * @param  array<string, int|bool|string|null>  $attributes
     */
    public function __construct(
        public array $attributes = [],
    ) {}

    public function has(string $column): bool
    {
        return array_key_exists($column, $this->attributes);
    }
}
