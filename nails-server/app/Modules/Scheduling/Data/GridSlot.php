<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\NotOfferedReason;
use Carbon\CarbonImmutable;

/**
 * Вільний слот сітки дня (задача 1.4.13, арх. 7.24): вікно рушія для майстра (аудиторія STAFF) — момент, з якого
 * вміщується еталонна послуга, — і чи пропонує його зараз сторінка запису.
 */
final readonly class GridSlot
{
    public function __construct(
        public CarbonImmutable $start,
        /** Початок + тривалість еталонної послуги в цього майстра. */
        public CarbonImmutable $end,
        /** Чи пропонує цей час сторінка запису саме зараз (тим самим рушієм і тим самим вибором). */
        public bool $offered,
        /** null — пропонується; інакше перша причина за пріоритетом NotOfferedReason. */
        public ?NotOfferedReason $notOfferedReason,
    ) {}
}
