<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\AppointmentSelections;
use App\Modules\Booking\Data\AppointmentSelection;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Models\AppointmentItem;
use App\Modules\Catalog\Enums\ServiceKind;

final class EloquentAppointmentSelections implements AppointmentSelections
{
    public function of(string $appointmentId): ?AppointmentSelection
    {
        $appointment = Appointment::query()->with('items')->find($appointmentId);

        if (! $appointment instanceof Appointment) {
            return null;
        }

        $items = $appointment->items->sortBy('position');
        $main = $items->first(static fn (AppointmentItem $item): bool => $item->kind !== ServiceKind::Addon);
        $addons = $items->filter(static fn (AppointmentItem $item): bool => $item->kind === ServiceKind::Addon);

        return $main === null ? null : new AppointmentSelection(
            serviceId: $main->service_id,
            addonIds: array_values($addons->map(static fn (AppointmentItem $item): string => $item->service_id)->all()),
            staffId: $appointment->staff_id,
        );
    }
}
