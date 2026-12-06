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
    public function occupied(string $staffId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = Appointment::query()
            ->where('staff_id', $staffId)
            ->whereIn('status', [AppointmentStatus::Pending->value, AppointmentStatus::Confirmed->value])
            ->whereRaw("occupied && tstzrange(to_timestamp(?), to_timestamp(?), '[)')", [$from->getTimestamp(), $to->getTimestamp()])
            ->orderByRaw('lower(occupied)')
            ->toBase()
            ->selectRaw('extract(epoch from lower(occupied))::bigint as lo, extract(epoch from upper(occupied))::bigint as hi')
            ->get();

        $ranges = [];

        foreach ($rows as $row) {
            $ranges[] = TimeRange::fromTimestamps((int) $row->lo, (int) $row->hi);
        }

        return $ranges;
    }
}
