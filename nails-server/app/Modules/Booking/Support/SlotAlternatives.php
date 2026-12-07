<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Data\SlotOption;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * Альтернативи для 409 slot_taken (арх. 6.5, крок 6): найближчі за часом вільні вікна того самого вибору й майстра
 * (для «будь-якого» — будь-якого з майстрів) від обраної дати на SEARCH_DAYS днів. Рушій сам обрізає вікна клієнта
 * мінімальним часом, горизонтом і ущільненням; для майстра (STAFF) відкидаються вікна, що вже почалися. Ближчі до
 * обраного моменту — першими, у відповіді — за часом. Для перенесення запит несе exclude_appointment_id.
 */
#[Scoped]
final readonly class SlotAlternatives
{
    /** Скільки альтернатив пропонувати. */
    public const int COUNT = 3;

    /** У скількох днях від обраної дати шукати. */
    public const int SEARCH_DAYS = 14;

    public function __construct(private Availability $availability) {}

    /**
     * @return list<SlotOption>
     */
    public function nearest(AvailabilityQuery $query, CarbonImmutable $start, string $timezone): array
    {
        $from = $start->setTimezone($timezone);
        $days = $this->availability->slots($query->forDates(
            $from->toDateString(),
            $from->addDays(self::SEARCH_DAYS - 1)->toDateString(),
        ));

        $now = $query->now->getTimestamp();
        $candidates = [];

        foreach ($days as $day) {
            foreach ($day->slots as $slot) {
                $at = $slot->start->getTimestamp();

                if ($at !== $start->getTimestamp() && $at >= $now) {
                    $candidates[] = new SlotOption($slot->start, $day->endOf($slot), $slot->staffId());
                }
            }
        }

        $distance = static fn (SlotOption $o): int => abs($o->start->getTimestamp() - $start->getTimestamp());
        usort($candidates, static fn (SlotOption $a, SlotOption $b): int => [$distance($a), $a->start->getTimestamp()] <=> [$distance($b), $b->start->getTimestamp()]);
        $nearest = array_slice($candidates, 0, self::COUNT);
        usort($nearest, static fn (SlotOption $a, SlotOption $b): int => $a->start->getTimestamp() <=> $b->start->getTimestamp());

        return $nearest;
    }
}
