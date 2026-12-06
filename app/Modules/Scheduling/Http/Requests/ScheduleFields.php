<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\IntervalKind;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Спільне для запитів розкладу (арх. 4.4, 7.4): формат часу, межі, розбір інтервалів і назви полів. Доменні правила
 * (перетини, перерви в робочому часі, режими винятків, дати від сьогодні) перевіряють Actions
 * (Scheduling\Support\ScheduleValidation), тож вони однакові й для агента.
 */
final class ScheduleFields
{
    /** Початок інтервалу: 00:00–23:59. */
    public const string START_TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';

    /** Кінець інтервалу: 00:01–24:00 (24:00 — до кінця доби). */
    public const string END_TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$|^24:00$/D';

    /** Інтервалів у тижневому шаблоні: кілька робочих проміжків і перерв на кожен день. */
    public const int TEMPLATE_INTERVALS_MAX = 70;

    /** Інтервалів в одному винятку. */
    public const int EXCEPTION_INTERVALS_MAX = 50;

    /** Примітка до винятку — один рядок. */
    public const int NOTE_MAX = 200;

    public const string PLAIN_TEXT = '/^[^\p{Cc}]*$/u';

    /**
     * Інтервали з запиту. Тип без значення — $defaultKind (для add_break — перерва, інакше робочий час).
     *
     * @return list<ScheduleInterval>
     */
    public static function intervals(FormRequest $request, IntervalKind $defaultKind = IntervalKind::Work): array
    {
        $intervals = [];

        foreach ((array) $request->input('intervals', []) as $index => $item) {
            $weekday = is_array($item) ? $item['weekday'] ?? null : null;
            $kind = is_array($item) ? $item['kind'] ?? null : null;

            $intervals[] = new ScheduleInterval(
                weekday: is_numeric($weekday) ? (int) $weekday : null,
                start: $request->string("intervals.{$index}.start")->toString(),
                end: $request->string("intervals.{$index}.end")->toString(),
                kind: is_string($kind) ? IntervalKind::from($kind) : $defaultKind,
            );
        }

        return $intervals;
    }

    /**
     * Назви полів у повідомленнях валідації.
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        $names = [];

        foreach (['valid_from', 'intervals', 'date_from', 'date_to', 'mode', 'note'] as $field) {
            $names[$field] = (string) __("scheduling.attributes.{$field}");
        }

        foreach (['weekday', 'start', 'end', 'kind'] as $field) {
            $names["intervals.*.{$field}"] = (string) __("scheduling.attributes.{$field}");
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'intervals.*.start.regex' => (string) __('scheduling.time_format'),
            'intervals.*.end.regex' => (string) __('scheduling.time_format'),
            'note.regex' => (string) __('scheduling.plain_text'),
        ];
    }
}
