<?php

namespace App\Modules\Ai\Agent;

use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Тексти дат, тривалостей і сум для картки відповіді, подій ходу й промпту (resources/lang/uk/agent.php). Дата завжди з
 * днем тижня (арх. 8.5.4): «вт, 8 грудня».
 */
final class AgentText
{
    /** «вт, 8 грудня» (або з великої: «Вт, 8 грудня»). */
    public static function date(string $date, bool $capitalize = false): string
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC') ?? CarbonImmutable::parse($date);
        $text = self::weekdayShort($day->dayOfWeekIso).', '.$day->day.' '.self::month($day->month);

        return $capitalize ? mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1) : $text;
    }

    public static function weekdayShort(int $isoWeekday): string
    {
        /** @var array<int, string> $names */
        $names = (array) __('agent.weekdays_short');

        return $names[$isoWeekday] ?? (string) $isoWeekday;
    }

    public static function weekday(int $isoWeekday): string
    {
        /** @var array<int, string> $names */
        $names = (array) __('agent.weekdays');

        return $names[$isoWeekday] ?? (string) $isoWeekday;
    }

    public static function month(int $month): string
    {
        /** @var array<int, string> $names */
        $names = (array) __('agent.months_genitive');

        return $names[$month] ?? (string) $month;
    }

    /** «45 хв», «1 год», «1,5 год», «2 год 15 хв». */
    public static function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return (string) __('agent.duration.minutes', ['minutes' => $minutes]);
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match ($rest) {
            0 => (string) __('agent.duration.hours', ['hours' => $hours]),
            30 => (string) __('agent.duration.hours', ['hours' => $hours.',5']),
            default => (string) __('agent.duration.hours_minutes', ['hours' => $hours, 'minutes' => $rest]),
        };
    }

    /** Сума в копійках → «650» або «650,50». */
    public static function money(int $amount): string
    {
        $units = intdiv($amount, 100);
        $cents = $amount % 100;

        return $cents === 0 ? (string) $units : $units.','.sprintf('%02d', $cents);
    }

    /** Останні цифри телефону без решти номера (арх. 8.5.2): «***45». */
    public static function phoneTail(?string $phone): ?string
    {
        $digits = $phone === null ? '' : (string) preg_replace('/\D+/', '', $phone);

        return strlen($digits) < 4 ? null : '***'.substr($digits, -2);
    }

    /**
     * Робочий день як людина його називає: проміжки робочого часу разом із перервами всередині («09:00–18:00»), перерви
     * окремо — «09:00–18:00, перерва 13:00–14:00».
     *
     * @param  list<TimeRange>  $work
     * @param  list<TimeRange>  $breaks
     */
    public static function workDay(array $work, array $breaks, string $timezone): string
    {
        $stamps = static fn (array $ranges): array => array_map(static fn (TimeRange $r): array => [$r->start->getTimestamp(), $r->end->getTimestamp()], $ranges);
        $clock = static fn (int $at): string => CarbonImmutable::createFromTimestampUTC($at)->setTimezone($timezone)->format('H:i');
        $spans = array_map(static fn (array $span): string => $clock($span[0]).'–'.$clock($span[1]), Gaps::normalize([...$stamps($work), ...$stamps($breaks)]));
        $pauses = array_map(static fn (array $span): string => $clock($span[0]).'–'.$clock($span[1]), Gaps::normalize($stamps($breaks)));

        return implode(', ', $spans).($pauses === [] ? '' : ', '.__('agent.prompt.breaks', ['breaks' => implode(', ', $pauses)]));
    }

    /** «Олена Петренко» → «Олена П.» (коротке ім'я для подій і рядків картки). */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($parts) < 2) {
            return trim($name);
        }

        return $parts[0].' '.mb_substr($parts[1], 0, 1).'.';
    }
}
