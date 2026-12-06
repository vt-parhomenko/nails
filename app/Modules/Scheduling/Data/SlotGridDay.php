<?php

namespace App\Modules\Scheduling\Data;

/**
 * Вільні слоти майстра на одну локальну дату (сітка слотів дня, задача 1.4.13, арх. 7.24).
 */
final readonly class SlotGridDay
{
    /**
     * @param  list<GridSlot>  $slots  за зростанням початку; порожній — вихідний, усе зайнято або немає еталонної послуги
     */
    public function __construct(
        public string $date,
        /**
         * Крок сітки, хв: slot_step_minutes правил дати або тривалість еталонної послуги з буферами (вікна впритул,
         * арх. 6.2); null — немає еталонної послуги.
         */
        public ?int $stepMinutes,
        public array $slots,
    ) {}
}
