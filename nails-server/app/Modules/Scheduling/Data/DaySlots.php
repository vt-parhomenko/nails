<?php

namespace App\Modules\Scheduling\Data;

use Carbon\CarbonImmutable;

/**
 * Вільні вікна на одну локальну дату тенанта (арх. 6.2): кожен момент початку один раз, за зростанням, з майстрами,
 * які можуть (mergeByTime, арх. 6.4), і serviceSpec кожного кандидата на цю дату. Порожній список вікон — день є в
 * діапазоні, але вікон немає (вихідний, усе зайнято, мінімальний час, «будь-який» вимкнено на цю дату).
 */
final readonly class DaySlots
{
    /**
     * @param  array<string, ServiceSpec>  $specs  майстер → serviceSpec на цю дату (кожен кандидат, за staff.position)
     * @param  list<Slot>  $slots
     * @param  array<string, int>  $steps  майстер → крок сітки вікон на цю дату, хв: slot_step_minutes правил дати
     *                                     або D + bb + ba, коли кроку немає (вікна впритул, арх. 6.2)
     */
    public function __construct(
        public string $date,
        public array $specs,
        public array $slots,
        public array $steps = [],
    ) {}

    /**
     * Моменти початку вікон (UTC) за зростанням.
     *
     * @return list<CarbonImmutable>
     */
    public function starts(): array
    {
        return array_map(static fn (Slot $slot): CarbonImmutable => $slot->start, $this->slots);
    }

    /** Вікно, що починається саме в $start, або null. */
    public function slotAt(CarbonImmutable $start): ?Slot
    {
        foreach ($this->slots as $slot) {
            if ($slot->start->getTimestamp() === $start->getTimestamp()) {
                return $slot;
            }
        }

        return null;
    }

    /** Кінець вікна для майстра, якого на нього призначимо. */
    public function endOf(Slot $slot): CarbonImmutable
    {
        return $slot->start->addMinutes($this->specs[$slot->staffId()]->durationMin);
    }
}
