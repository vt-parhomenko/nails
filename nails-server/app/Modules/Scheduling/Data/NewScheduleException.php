<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\ExceptionSource;

/**
 * Новий виняток розкладу (POST /staff/{id}/schedule/exceptions; з AI-віхи — пункти плану set_schedule_override,
 * set_day_off, block_time, арх. 4.4). Дати — локальні дати тенанта Y-m-d, обидві включно.
 */
final readonly class NewScheduleException
{
    /**
     * @param  list<ScheduleInterval>  $intervals
     */
    public function __construct(
        public string $dateFrom,
        public string $dateTo,
        public ExceptionMode $mode,
        public array $intervals = [],
        public ?string $note = null,
        public ExceptionSource $source = ExceptionSource::Manual,
    ) {}
}
