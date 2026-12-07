<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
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

    public function digests(Member $member, AppointmentDigestQuery $query): array
    {
        $appointments = Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->with('items')
            // Межі — з явним зсувом: значення не залежить від часового поясу сесії PostgreSQL.
            ->where('starts_at', '>=', $query->from->format('Y-m-d H:i:sP'))
            ->where('starts_at', '<', $query->to->format('Y-m-d H:i:sP'))
            ->when($query->staffId !== null, fn ($q) => $q->where('staff_id', $query->staffId))
            ->when($query->clientId !== null, fn ($q) => $q->where('client_id', $query->clientId))
            ->when($query->statuses !== [], fn ($q) => $q->whereIn('status', array_map(static fn (AppointmentStatus $s): string => $s->value, $query->statuses)))
            ->when($query->startsAt !== null, fn ($q) => $q->where('starts_at', $query->startsAt?->format('Y-m-d H:i:sP')))
            ->orderBy('starts_at', $query->newestFirst ? 'desc' : 'asc')
            ->orderBy('id')
            ->limit($query->limit)
            ->get();

        return $this->toDigests(array_values($appointments->all()));
    }

    public function digest(Member $member, string $appointmentId): ?AppointmentDigest
    {
        $appointment = Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->with('items')
            ->whereKey($appointmentId)
            ->first();

        return $appointment === null ? null : $this->toDigests([$appointment])[0];
    }

    public function digestsOf(Member $member, array $appointmentIds): array
    {
        if ($appointmentIds === []) {
            return [];
        }

        $appointments = Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->with('items')
            ->whereKey(array_values(array_unique($appointmentIds)))
            ->get();
        $result = [];

        foreach ($this->toDigests(array_values($appointments->all())) as $digest) {
            $result[$digest->id] = $digest;
        }

        return $result;
    }

    /**
     * @param  list<Appointment>  $appointments
     * @return list<AppointmentDigest>
     */
    private function toDigests(array $appointments): array
    {
        $clients = $this->clients->summaries(array_values(array_unique(array_map(static fn (Appointment $a): string => $a->client_id, $appointments))));

        return array_map(static fn (Appointment $a): AppointmentDigest => new AppointmentDigest(
            id: $a->id,
            staffId: $a->staff_id,
            clientId: $a->client_id,
            clientName: isset($clients[$a->client_id]) ? $clients[$a->client_id]->displayName : $a->client_name_snapshot,
            status: $a->status,
            source: $a->source,
            startsAt: $a->starts_at->toImmutable(),
            endsAt: $a->ends_at->toImmutable(),
            bufferBeforeMin: $a->buffer_before_min,
            bufferAfterMin: $a->buffer_after_min,
            services: array_values($a->items->map(static fn (AppointmentItem $item): array => [
                'id' => $item->service_id,
                'name' => $item->name_snapshot,
                'kind' => $item->kind,
                'duration_min' => $item->duration_min,
            ])->all()),
            totalPriceAmount: $a->total_price_amount,
            clientComment: $a->client_comment,
            outsideHours: $a->outside_hours,
            version: $a->version,
        ), $appointments);
    }
}
