<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\ServiceSpec;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * Чому обраного клієнтом часу немає серед його вікон (повторна перевірка під lock, арх. 6.5, крок 5):
 * - час перетинає чужий запис (з буферами — так само, як EXCLUDE у БД) у кожного майстра, що міг би його взяти, —
 *   його щойно зайняли: SlotUnavailable → 409 slot_taken;
 * - інакше час вільний, але не пропонується (ущільнення, мінімальний час, горизонт, сітка, графік, вибір більше
 *   ніхто не виконує): TimeNotOffered → 409 slot_not_offered.
 * Альтернативи однакові для обох — найближчі вікна того самого вибору (SlotAlternatives).
 */
#[Scoped]
final readonly class SlotRejection
{
    public function __construct(
        private StaffOccupancy $occupancy,
        private SlotAlternatives $alternatives,
    ) {}

    /**
     * @param  array<string, ServiceSpec>  $specs  майстри, що могли б узяти час, і їхній serviceSpec на цю дату
     */
    public function forClient(AvailabilityQuery $query, array $specs, CarbonImmutable $start, string $timezone): SlotUnavailable|TimeNotOffered
    {
        $alternatives = $this->alternatives->nearest($query, $start, $timezone);

        return $this->takenForAll($specs, $start, $query->excludeAppointmentId)
            ? new SlotUnavailable($alternatives)
            : new TimeNotOffered($alternatives);
    }

    /**
     * Чи перетинає запис [start − bb, start + D + ba) чужі зайнятості в кожного з майстрів. Немає майстрів — ні.
     *
     * @param  array<string, ServiceSpec>  $specs
     */
    private function takenForAll(array $specs, CarbonImmutable $start, ?string $excludeAppointmentId): bool
    {
        if ($specs === []) {
            return false;
        }

        foreach ($specs as $staffId => $spec) {
            $from = $start->subMinutes($spec->bufferBeforeMin);
            $to = $start->addMinutes($spec->durationMin + $spec->bufferAfterMin);

            if ($this->occupancy->occupied([(string) $staffId], $from, $to, $excludeAppointmentId)[(string) $staffId] === []) {
                return false;
            }
        }

        return true;
    }
}
