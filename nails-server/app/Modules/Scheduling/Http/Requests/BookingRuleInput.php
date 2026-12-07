<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Enums\ConfirmationMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Спільне для запитів правил запису (арх. 4.4, 7.4): межі значень, правила полів і розбір введеного. Загальні правила
 * (PUT /booking-rules) вимагають кожне поле; період — лише ті, що перевизначає (null — «як у загальних правилах»).
 */
final class BookingRuleInput
{
    /** Найбільший мінімальний час до запису, хв (30 днів). */
    public const int MIN_LEAD_MAX = 43_200;

    /** Найдальший горизонт, днів. */
    public const int HORIZON_MAX = 365;

    public const int SLOT_STEP_MIN = 5;

    /** Найбільший крок сітки, хв (8 год). */
    public const int SLOT_STEP_MAX = 480;

    /** Найдовша перерва до чи після запису, хв (як у послуги). */
    public const int BUFFER_MAX = 240;

    /** Найбільше N для ущільнення. */
    public const int COMPACTION_SLOTS_MAX = 20;

    /** Час нагадування: 00:00–23:59. */
    public const string TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';

    /**
     * Правила полів, які може перевизначити період (і які є в загальних правилах).
     *
     * @param  list<string>  $presence  на початок кожного правила: ['required'] для загальних, ['sometimes', 'nullable'] для періоду
     * @return array<string, list<mixed>>
     */
    public static function periodFields(array $presence): array
    {
        return [
            'min_lead_minutes' => [...$presence, 'integer', 'min:0', 'max:'.self::MIN_LEAD_MAX],
            'horizon_days' => [...$presence, 'integer', 'min:1', 'max:'.self::HORIZON_MAX],
            'default_buffer_before_min' => [...$presence, 'integer', 'min:0', 'max:'.self::BUFFER_MAX],
            'default_buffer_after_min' => [...$presence, 'integer', 'min:0', 'max:'.self::BUFFER_MAX],
            'compaction_enabled' => [...$presence, 'boolean'],
            'compaction_slots' => [...$presence, 'integer', 'min:1', 'max:'.self::COMPACTION_SLOTS_MAX],
            'confirmation_mode' => [...$presence, Rule::enum(ConfirmationMode::class)],
            'allow_any_staff' => [...$presence, 'boolean'],
        ];
    }

    /**
     * Значення з запиту для перелічених полів, що в ньому є (булеві — bool, числа — int).
     *
     * @param  list<string>  $columns
     * @return array<string, int|bool|string|null>
     */
    public static function values(FormRequest $request, array $columns): array
    {
        $values = [];

        foreach ($columns as $column) {
            if (! $request->has($column)) {
                continue;
            }

            $value = $request->input($column);

            $values[$column] = match (true) {
                $value === null => null,
                in_array($column, ['compaction_enabled', 'allow_any_staff', 'reminders_enabled'], true) => $request->boolean($column),
                in_array($column, ['confirmation_mode', 'reminder_time', 'date_from', 'date_to'], true) => (string) $value,
                default => $request->integer($column),
            };
        }

        return $values;
    }

    /**
     * Назви полів у повідомленнях валідації.
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        $names = [];

        foreach ([
            'min_lead_minutes', 'horizon_days', 'slot_step_minutes', 'default_buffer_before_min', 'default_buffer_after_min',
            'compaction_enabled', 'compaction_slots', 'confirmation_mode', 'allow_any_staff', 'reminders_enabled',
            'reminder_time', 'date_from', 'date_to',
        ] as $field) {
            $names[$field] = (string) __("scheduling.attributes.{$field}");
        }

        return $names;
    }
}
