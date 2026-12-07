<?php

namespace App\Platform\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Включний діапазон календарних дат тенанта (YYYY-MM-DD, арх. 7.1) — параметри from/to списків і календаря.
 *
 * Дати зберігаються як північ UTC, тож порівнюються й перебираються без впливу переходів на літній час;
 * межі в часі рахуються вже в часовому поясі тенанта: [from 00:00, to + 1 день 00:00) у його поясі.
 */
final readonly class LocalDateRange
{
    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}

    public static function fromStrings(string $from, string $to): self
    {
        $range = new self(self::date($from), self::date($to));

        if ($range->to->lessThan($range->from)) {
            throw new InvalidArgumentException("Date range end [{$to}] is before its start [{$from}].");
        }

        return $range;
    }

    /** Кількість днів у діапазоні, включно з обома кінцями. */
    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    /**
     * @return list<string> дати Y-m-d за зростанням
     */
    public function dates(): array
    {
        $dates = [];

        for ($day = $this->from; $day->lessThanOrEqualTo($this->to); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /** Перший момент діапазону: from 00:00 у поясі тенанта, переведений в UTC. */
    public function startsAt(string $timezone): CarbonImmutable
    {
        return self::midnight($this->from, $timezone);
    }

    /** Момент одразу після діапазону (не включно): (to + 1 день) 00:00 у поясі тенанта, в UTC. */
    public function endsAt(string $timezone): CarbonImmutable
    {
        return self::midnight($this->to->addDay(), $timezone);
    }

    public static function isDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

        return $parsed !== null && $parsed->toDateString() === $value;
    }

    private static function date(string $value): CarbonImmutable
    {
        if (! self::isDate($value)) {
            throw new InvalidArgumentException("Dates must be Y-m-d, got [{$value}].");
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') ?? throw new InvalidArgumentException($value);
    }

    private static function midnight(CarbonImmutable $date, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date->toDateString(), $timezone)?->utc()
            ?? throw new InvalidArgumentException("Invalid date [{$date->toDateString()}] in [{$timezone}].");
    }
}
