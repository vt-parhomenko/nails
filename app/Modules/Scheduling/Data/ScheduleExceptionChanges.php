<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\ExceptionMode;

/**
 * Зміни винятку розкладу (PATCH /staff/{id}/schedule/exceptions/{exception}) за семантикою PATCH: null — поле
 * лишається як було (note очищає порожній рядок — його нормалізує запит до clearNote). intervals — список цілком.
 */
final readonly class ScheduleExceptionChanges
{
    /**
     * @param  list<ScheduleInterval>|null  $intervals
     */
    public function __construct(
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        public ?ExceptionMode $mode = null,
        public ?string $note = null,
        public bool $clearNote = false,
        public ?array $intervals = null,
    ) {}
}
