<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\ExceptionSource;
use Carbon\CarbonImmutable;

/**
 * Виняток розкладу для API (арх. 4.4, 7.4).
 */
final readonly class ScheduleExceptionView
{
    /**
     * @param  list<ScheduleInterval>  $intervals  за днем тижня й часом
     */
    public function __construct(
        public string $id,
        public string $staffId,
        public string $dateFrom,
        public string $dateTo,
        public ExceptionMode $mode,
        public ?string $note,
        public ExceptionSource $source,
        public array $intervals,
        public CarbonImmutable $createdAt,
        public int $version,
    ) {}
}
