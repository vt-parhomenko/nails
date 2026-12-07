<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\IdentityBookings;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Clients\Data\ChannelIdentityView;
use App\Platform\Http\RoutePatterns;
use Carbon\CarbonImmutable;

final class EloquentIdentityBookings implements IdentityBookings
{
    public function visibleTo(ChannelIdentityView $identity, ?CarbonImmutable $from = null): array
    {
        $query = Appointment::query()->withGlobalScope('identity', new VisibleToIdentity($identity))->orderBy('starts_at')->orderBy('id');

        if ($from !== null) {
            $query->where('ends_at', '>=', $from->utc()->format('Y-m-d H:i:s.uP'));
        }

        return array_values(array_map(static fn (mixed $id): string => (string) $id, $query->pluck('id')->all()));
    }

    public function visibleByPublicId(ChannelIdentityView $identity, string $publicId): ?string
    {
        if (preg_match('/^'.RoutePatterns::UUID.'$/D', $publicId) !== 1) {
            return null;
        }

        $id = Appointment::query()->withGlobalScope('identity', new VisibleToIdentity($identity))->where('public_id', $publicId)->value('id');

        return $id === null ? null : (string) $id;
    }
}
