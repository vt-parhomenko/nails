<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Enums\ConfirmationMode;

/**
 * Колонки правил запису (арх. 4.4) і перетворення значень рядка booking_rules: цілі числа, булеві, режим
 * підтвердження й час нагадування 'HH:MM'. У рядку періоду NULL — «успадкувати з дефолту»; поля нагадувань
 * беруться лише з дефолтного рядка, тож у періоді їх немає.
 */
final class BookingRuleFields
{
    /** Поля, які період може перевизначити. */
    public const array PERIOD = [
        'min_lead_minutes', 'horizon_days', 'slot_step_minutes', 'default_buffer_before_min', 'default_buffer_after_min',
        'compaction_enabled', 'compaction_slots', 'confirmation_mode', 'allow_any_staff',
    ];

    /** Поля лише дефолтного рядка. */
    public const array REMINDERS = ['reminders_enabled', 'reminder_time'];

    /** Поля, які може бути NULL і в дефолтному рядку (крок сітки: NULL — вікна впритул). */
    public const array NULLABLE_IN_DEFAULT = ['slot_step_minutes'];

    private const array BOOLEANS = ['compaction_enabled', 'allow_any_staff', 'reminders_enabled'];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::PERIOD, ...self::REMINDERS];
    }

    /**
     * Значення колонок рядка для API, журналу й порівняння: числа — int, прапорці — bool, режим — рядок,
     * час — 'HH:MM'.
     *
     * @param  list<string>  $columns
     * @return array<string, int|bool|string|null>
     */
    public static function values(object $row, array $columns): array
    {
        $values = [];

        foreach ($columns as $column) {
            $values[$column] = self::normalize($column, $row->{$column} ?? null);
        }

        return $values;
    }

    public static function normalize(string $column, mixed $value): int|bool|string|null
    {
        if ($value === null) {
            return null;
        }

        return match (true) {
            in_array($column, self::BOOLEANS, true) => (bool) $value,
            $column === 'confirmation_mode' => $value instanceof ConfirmationMode ? $value->value : (string) $value,
            $column === 'reminder_time' => substr((string) $value, 0, 5),
            default => (int) $value,
        };
    }
}
