<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Booking\Models\Appointment;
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
}
