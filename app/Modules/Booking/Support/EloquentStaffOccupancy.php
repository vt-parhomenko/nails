<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Models\Appointment;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Зайнятість з appointments.occupied (заповнює тригер, арх. 4.6). Межі діапазону читаються як epoch,
 * тож результат не залежить від часового поясу сесії PostgreSQL.
 */
final class EloquentStaffOccupancy implements StaffOccupancy
{
    public function occupied(array $staffIds, CarbonImmutable $from, CarbonImmutable $to, ?string $excludeAppointmentId = null): array
    {
        $result = array_fill_keys($staffIds, []);

        if ($staffIds === []) {
            return $result;
        }

        $rows = Appointment::query()
            ->whereIn('staff_id', $staffIds)
            ->whereIn('status', [AppointmentStatus::Pending->value, AppointmentStatus::Confirmed->value])
            ->when($excludeAppointmentId !== null, fn ($q) => $q->where('id', '!=', $excludeAppointmentId))
            ->whereRaw("occupied && tstzrange(to_timestamp(?), to_timestamp(?), '[)')", [$from->getTimestamp(), $to->getTimestamp()])
            ->orderByRaw('lower(occupied)')
            ->toBase()
            ->selectRaw('staff_id, extract(epoch from lower(occupied))::bigint as lo, extract(epoch from upper(occupied))::bigint as hi')
            ->get();

        foreach ($rows as $row) {
            $result[(string) $row->staff_id][] = TimeRange::fromTimestamps((int) $row->lo, (int) $row->hi);
        }

        return $result;
    }
}
