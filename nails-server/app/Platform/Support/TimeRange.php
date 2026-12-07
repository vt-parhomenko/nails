<?php

namespace App\Platform\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Напіввідкритий проміжок часу [start, end) у UTC — так само, як tstzrange '[)' у PostgreSQL (арх. 4.6).
 */
final readonly class TimeRange
{
    public CarbonImmutable $start;

    public CarbonImmutable $end;

    public function __construct(CarbonImmutable $start, CarbonImmutable $end)
    {
        if ($end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('A time range must end after it starts.');
        }

        $this->start = $start->utc();
        $this->end = $end->utc();
    }

    public static function fromTimestamps(int $start, int $end): self
    {
        return new self(CarbonImmutable::createFromTimestampUTC($start), CarbonImmutable::createFromTimestampUTC($end));
    }
}
