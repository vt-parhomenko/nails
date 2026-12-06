<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\CalendarAppointment;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Models\AppointmentItem;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;

final class EloquentStaffAppointments implements StaffAppointments
{
    public function __construct(private readonly ClientDirectory $clients) {}

    public function startingBetween(array $staffIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($staffIds === []) {
            return [];
        }

        $appointments = Appointment::query()
            ->with('items')
            ->whereIn('staff_id', $staffIds)
            ->whereNotIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Declined->value])
            // Межі — з явним зсувом: значення не залежить від часового поясу сесії PostgreSQL.
            ->where('starts_at', '>=', $from->format('Y-m-d H:i:sP'))
            ->where('starts_at', '<', $to->format('Y-m-d H:i:sP'))
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $clients = $this->clients->summaries(array_values(array_unique($appointments->pluck('client_id')->all())));

        return array_values($appointments->map(static fn (Appointment $a): CalendarAppointment => new CalendarAppointment(
            id: $a->id,
            staffId: $a->staff_id,
            status: $a->status,
            startsAt: $a->starts_at->toImmutable(),
            endsAt: $a->ends_at->toImmutable(),
            bufferBeforeMin: $a->buffer_before_min,
            bufferAfterMin: $a->buffer_after_min,
            clientName: isset($clients[$a->client_id]) ? $clients[$a->client_id]->displayName : $a->client_name_snapshot,
            serviceNames: array_values($a->items->map(static fn (AppointmentItem $item): string => $item->name_snapshot)->all()),
        ))->all());
    }

    public function isVisibleTo(Member $member, string $appointmentId): bool
    {
        return Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->whereKey($appointmentId)
            ->exists();
    }
}
