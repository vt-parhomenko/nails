<?php

namespace App\Modules\Clients\Data;

use Carbon\CarbonImmutable;

/**
 * Лічильники візитів клієнта (арх. 4.5, 7.20): усі записи, крім скасованих і відхилених; виконані; неявки; початок
 * останнього виконаного. Рахує модуль Booking зі своїх записів і передає Action RecordClientVisitStats.
 */
final readonly class ClientVisitStats
{
    public function __construct(
        public int $visits = 0,
        public int $completed = 0,
        public int $noShows = 0,
        public ?CarbonImmutable $lastVisitAt = null,
    ) {}
}
