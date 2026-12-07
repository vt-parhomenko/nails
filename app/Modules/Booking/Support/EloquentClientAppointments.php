<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Booking\Data\ClientVisitDigest;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Models\AppointmentItem;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

final class EloquentClientAppointments implements ClientAppointments
{
    public function clientIdsOfStaff(string $staffId): Builder
    {
        // toBase() застосовує TenantScope: підзапит обмежено тенантом і без RLS.
        return Appointment::query()->select('client_id')->where('staff_id', $staffId)->toBase();
    }

    public function recentClientActivity(CarbonImmutable $now, CarbonImmutable $since): Builder
    {
        return Appointment::query()
            ->selectRaw('client_id, min(abs(extract(epoch from (starts_at - ?::timestamptz)))) as distance', [$now->utc()->format('Y-m-d H:i:s.uP')])
            ->where('starts_at', '>=', $since->utc()->format('Y-m-d H:i:s.uP'))
            ->groupBy('client_id')
            ->toBase();
    }

    public function clientIdsWithServices(array $serviceIds): Builder
    {
        return Appointment::query()
            ->select('client_id')
            ->whereNotIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Declined->value])
            ->whereHas('items', fn ($items) => $items->whereIn('service_id', $serviceIds === [] ? [''] : $serviceIds))
            ->toBase();
    }

    public function visitDigests(Member $member, array $clientIds, CarbonImmutable $now): array
    {
        if ($clientIds === []) {
            return [];
        }

        $at = $now->utc()->format('Y-m-d H:i:s.uP');
        $visible = fn () => Appointment::query()
            ->withGlobalScope(VisibleToActor::class, new VisibleToActor($member))
            ->whereIn('client_id', $clientIds);

        $last = $visible()
            ->with('items')
            ->where('status', AppointmentStatus::Completed->value)
            ->selectRaw('distinct on (client_id) *')
            ->orderBy('client_id')
            ->orderByDesc('starts_at')
            ->get()
            ->keyBy('client_id');

        $next = $visible()
            ->whereIn('status', [AppointmentStatus::Pending->value, AppointmentStatus::Confirmed->value])
            ->where('starts_at', '>=', $at)
            ->selectRaw('distinct on (client_id) *')
            ->orderBy('client_id')
            ->orderBy('starts_at')
            ->get()
            ->keyBy('client_id');

        $digests = [];

        foreach ($clientIds as $clientId) {
            $visit = $last->get($clientId);
            $upcoming = $next->get($clientId);
            $digests[$clientId] = new ClientVisitDigest(
                clientId: $clientId,
                lastVisitAt: $visit?->starts_at->toImmutable(),
                lastServiceNames: $visit === null ? [] : array_values($visit->items->map(static fn (AppointmentItem $item): string => $item->name_snapshot)->all()),
                lastServiceId: $visit?->items->first()?->service_id,
                nextStartsAt: $upcoming?->starts_at->toImmutable(),
                nextAppointmentId: $upcoming?->id,
            );
        }

        return $digests;
    }
}
