<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\IntervalKind;

/**
 * Інтервал тижневого шаблону чи винятку розкладу (арх. 4.4): день тижня ISO (1 = понеділок … 7 = неділя; null —
 * кожен день періоду винятку), локальний час тенанта 'HH:MM' (кінець може бути '24:00'), робочий час чи перерва.
 */
final readonly class ScheduleInterval
{
    public function __construct(
        public ?int $weekday,
        public string $start,
        public string $end,
        public IntervalKind $kind = IntervalKind::Work,
    ) {}

    /**
     * З рядка БД: час — 'HH:MM:SS', у відповіді API — 'HH:MM'.
     */
    public static function fromRow(?int $weekday, string $start, string $end, IntervalKind $kind): self
    {
        return new self($weekday, substr($start, 0, 5), substr($end, 0, 5), $kind);
    }

    public function startMinutes(): int
    {
        return self::minutes($this->start);
    }

    public function endMinutes(): int
    {
        return self::minutes($this->end);
    }

    /** Чи діє інтервал у цей день тижня (null — щодня). */
    public function appliesTo(int $weekday): bool
    {
        return $this->weekday === null || $this->weekday === $weekday;
    }

    /**
     * Для журналу змін і порівняння станів.
     *
     * @return array{weekday: int|null, start: string, end: string, kind: string}
     */
    public function toArray(): array
    {
        return ['weekday' => $this->weekday, 'start' => $this->start, 'end' => $this->end, 'kind' => $this->kind->value];
    }

    /**
     * Канонічний порядок: день тижня (null — першим), початок, кінець, тип.
     *
     * @param  list<self>  $intervals
     * @return list<self>
     */
    public static function sorted(array $intervals): array
    {
        usort($intervals, static fn (self $a, self $b): int => [$a->weekday ?? 0, $a->start, $a->end, $a->kind->value]
            <=> [$b->weekday ?? 0, $b->start, $b->end, $b->kind->value]);

        return $intervals;
    }

    private static function minutes(string $time): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
