<?php

namespace App\Modules\Ai\Agent;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Відносні дати й час агента майстра (арх. 8.5.5, 6.3; задача 1.5.5) у часовому поясі тенанта (Europe/Kyiv):
 * модель отримує календарну таблицю й повертає абсолютні дати, а невизначеності розв'язуються тут.
 *
 * - сьогодні / завтра / післязавтра — зсув на N календарних днів (не 24 год: у день переходу на літній час доба має
 *   23 год, на зимовий — 25);
 * - «в п'ятницю» без «цю/наступну» — найближча п'ятниця строго після сьогодні [П];
 * - «цей / наступний тиждень» — ISO-тижні пн–нд;
 * - частини доби (6.3): morning — від початку роботи до 12:00, day — 12:00–17:00, after_lunch — від кінця обідньої
 *   перерви (без перерви — від ai_settings.after_lunch_starts_at, 13:00) [П], evening — від 17:00 до кінця роботи;
 * - «о шостій», «на три» — той з варіантів (06:00 / 18:00), що потрапляє в робочі години; жоден — вечірній з позначкою
 *   «поза графіком» (conflict у картці);
 * - дату не названо — дата екрана дня, інакше сьогодні, якщо названий час ще не минув і день робочий, інакше
 *   найближчий робочий день;
 * - локальна дата й час → момент: неіснуючий час переходу на літній (03:00–03:59 останньої неділі березня) зсувається
 *   на годину вперед, повторений час переходу на зимовий — перше входження.
 *
 * Без стану, крім поясу: новий на кожен хід. Перехід року й DST перевіряють тести (Carbon::setTestNow).
 */
final readonly class RelativeDateResolver
{
    public const array PARTS_OF_DAY = ['morning', 'day', 'after_lunch', 'evening'];

    public function __construct(public string $timezone) {}

    public function today(CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTimezone($this->timezone)->startOfDay();
    }

    /** Дата через $days календарних днів від сьогодні (0 — сьогодні, 1 — завтра, 2 — післязавтра). */
    public function relativeDay(CarbonImmutable $now, int $days): string
    {
        return $this->today($now)->addDays($days)->toDateString();
    }

    /** Найближчий день тижня (ISO: 1 — понеділок … 7 — неділя) строго після сьогодні. */
    public function nextWeekday(CarbonImmutable $now, int $isoWeekday): string
    {
        if ($isoWeekday < 1 || $isoWeekday > 7) {
            throw new InvalidArgumentException("ISO weekday must be 1–7, got {$isoWeekday}.");
        }

        $today = $this->today($now);
        $days = ($isoWeekday - $today->dayOfWeekIso + 7) % 7;

        return $today->addDays($days === 0 ? 7 : $days)->toDateString();
    }

    /**
     * Поточний ISO-тиждень (пн–нд), що містить сьогодні.
     *
     * @return array{string, string}
     */
    public function thisWeek(CarbonImmutable $now): array
    {
        $monday = $this->today($now)->startOfWeek(CarbonImmutable::MONDAY);

        return [$monday->toDateString(), $monday->addDays(6)->toDateString()];
    }

    /**
     * Наступний ISO-тиждень: понеділок після поточного тижня — неділя.
     *
     * @return array{string, string}
     */
    public function nextWeek(CarbonImmutable $now): array
    {
        $monday = $this->today($now)->startOfWeek(CarbonImmutable::MONDAY)->addWeek();

        return [$monday->toDateString(), $monday->addDays(6)->toDateString()];
    }

    /**
     * Календарна таблиця для промпту (арх. 8.5.2): $days днів від сьогодні з мітками «сьогодні», «завтра»,
     * «післязавтра», «цей тиждень», «наступний тиждень».
     *
     * @return list<array{date: string, weekday: int, labels: list<string>}> weekday — ISO 1–7
     */
    public function calendar(CarbonImmutable $now, int $days = 14): array
    {
        $today = $this->today($now);
        [$thisFrom, $thisTo] = $this->thisWeek($now);
        [$nextFrom, $nextTo] = $this->nextWeek($now);
        $named = [0 => 'today', 1 => 'tomorrow', 2 => 'day_after_tomorrow'];
        $rows = [];

        for ($i = 0; $i < $days; $i++) {
            $date = $today->addDays($i);
            $day = $date->toDateString();
            $labels = isset($named[$i]) ? [$named[$i]] : [];

            if ($day >= $thisFrom && $day <= $thisTo) {
                $labels[] = 'this_week';
            } elseif ($day >= $nextFrom && $day <= $nextTo) {
                $labels[] = 'next_week';
            }

            $rows[] = ['date' => $day, 'weekday' => $date->dayOfWeekIso, 'labels' => $labels];
        }

        return $rows;
    }

    /**
     * Межі частини доби на дату (арх. 6.3) у хвилинах від локальної півночі: [від, до). Робочий час і перерви — так,
     * як їх рахує розклад майстра на цю дату (хвилини від півночі). null — вихідний або частина доби порожня.
     *
     * @param  list<array{int, int}>  $work
     * @param  list<array{int, int}>  $breaks
     * @return array{int, int}|null
     */
    public function partOfDay(string $part, array $work, array $breaks, string $afterLunchDefault = '13:00'): ?array
    {
        if ($work === []) {
            return null;
        }

        $workStart = min(array_column($work, 0));
        $workEnd = max(array_column($work, 1));

        [$from, $to] = match ($part) {
            'morning' => [$workStart, 12 * 60],
            'day' => [12 * 60, 17 * 60],
            'after_lunch' => [$this->lunchEnd($breaks) ?? self::minutes($afterLunchDefault), $workEnd],
            'evening' => [17 * 60, $workEnd],
            default => throw new InvalidArgumentException("Unknown part of day [{$part}]."),
        };

        return $from < $to ? [$from, $to] : null;
    }

    /**
     * «О шостій», «на три» (година без уточнення ранок/вечір): варіант, що потрапляє в робочі години, — ранковий
     * (якщо працює) чи вечірній; якщо жоден — вечірній з outside = true. Година ≥ 13 — як є.
     *
     * @param  list<array{int, int}>  $work  робочі проміжки дати, хвилини від півночі
     * @return array{time: string, outside: bool}
     */
    public function hourOnClock(int $hour, int $minute, array $work): array
    {
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            throw new InvalidArgumentException('An hour must be 0–23 and a minute 0–59.');
        }

        $inWork = static function (int $at) use ($work): bool {
            foreach ($work as [$start, $end]) {
                if ($at >= $start && $at < $end) {
                    return true;
                }
            }

            return false;
        };

        if ($hour >= 13 || $hour === 0) {
            $at = $hour * 60 + $minute;

            return ['time' => self::clock($at), 'outside' => ! $inWork($at)];
        }

        $morning = ($hour % 12) * 60 + $minute;
        $evening = $morning + 12 * 60;

        return match (true) {
            $inWork($morning) => ['time' => self::clock($morning), 'outside' => false],
            $inWork($evening) => ['time' => self::clock($evening), 'outside' => false],
            default => ['time' => self::clock($evening), 'outside' => true],
        };
    }

    /**
     * Дата команди, у якій дату не названо (арх. 8.5.5): дата екрана дня; інакше сьогодні, якщо названий час ще не минув
     * і сьогодні робочий день; інакше найближчий робочий день (до 14 днів наперед, інакше завтра).
     *
     * @param  callable(string): bool  $isWorkingDay  чи працює майстер у цю дату (Y-m-d)
     */
    public function defaultDate(CarbonImmutable $now, ?string $screenDate, ?string $time, callable $isWorkingDay): string
    {
        if ($screenDate !== null) {
            return $screenDate;
        }

        $today = $this->today($now);
        $local = $now->setTimezone($this->timezone);
        $notPassed = $time === null || self::minutes($time) > $local->hour * 60 + $local->minute;

        if ($notPassed && $isWorkingDay($today->toDateString())) {
            return $today->toDateString();
        }

        for ($i = 1; $i <= 14; $i++) {
            $date = $today->addDays($i)->toDateString();

            if ($isWorkingDay($date)) {
                return $date;
            }
        }

        return $today->addDay()->toDateString();
    }

    /**
     * Момент локальної дати й часу тенанта (UTC). Час, якого в цю дату немає (перехід на літній час), — на годину
     * пізніше; повторений (перехід на зимовий) — перше входження.
     */
    public function at(string $date, string $time): CarbonImmutable
    {
        $minutes = self::minutes($time);
        $midnight = CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone)
            ?? throw new InvalidArgumentException("Invalid date [{$date}].");

        if ($midnight->toDateString() !== $date) {
            throw new InvalidArgumentException("Invalid date [{$date}].");
        }

        $local = $midnight->setTime(intdiv($minutes, 60), $minutes % 60);

        // Carbon сам зсуває неіснуючий час уперед і обирає перше входження повтореного.
        return $local->utc();
    }

    /** Хвилини від півночі моменту в поясі тенанта. */
    public function minutesOf(CarbonImmutable $moment): int
    {
        $local = $moment->setTimezone($this->timezone);

        return $local->hour * 60 + $local->minute;
    }

    /** 'HH:MM' → хвилини від півночі. */
    public static function minutes(string $time): int
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $m) !== 1) {
            throw new InvalidArgumentException("Time must be HH:MM, got [{$time}].");
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /** Хвилини від півночі → 'HH:MM' (24:00 — кінець доби). */
    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public static function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value) === 1;
    }

    /**
     * Кінець обідньої перерви: перерва, що закінчується найпізніше до 16:00 (обід, а не вечірня пауза), інакше null.
     *
     * @param  list<array{int, int}>  $breaks
     */
    private function lunchEnd(array $breaks): ?int
    {
        $ends = array_filter(array_column($breaks, 1), static fn (int $end): bool => $end <= 16 * 60 && $end > 10 * 60);

        return $ends === [] ? null : max($ends);
    }
}
