<?php

namespace App\Modules\Scheduling\Data;

/**
 * Межі клієнтського запису з правил (арх. 4.4, 6.1): найменший час до початку запису й горизонт у днях від
 * сьогоднішньої дати тенанта. Сторінка запису будує з них календар (які місяці показувати); самі вікна з цими
 * обмеженнями рахує сервер.
 */
final readonly class BookingWindow
{
    public function __construct(
        public int $minLeadMinutes,
        public int $horizonDays,
    ) {}
}
