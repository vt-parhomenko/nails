<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Data\ManagedAppointment;
use App\Modules\Booking\Models\Appointment;
use App\Modules\Booking\Models\AppointmentItem;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Enums\TenantMode;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * Запис за посиланням керування /b/{code} (арх. 11.5; задача 1.3.3) — для сторінки й публічного API. Викликається в
 * транзакції тенанта (tenant.manage_code); дані тенанта й майстра — через TenantDirectory (арх. 3.2, правило 2).
 * Назви послуг — знімки позицій запису (appointment_items.name_snapshot): те, на що клієнт записувався.
 */
#[Scoped]
final readonly class ManagedAppointments
{
    public function __construct(private TenantDirectory $tenants) {}

    /** null — запису (чи тенанта) не видно. */
    public function find(string $tenantId, string $appointmentId): ?ManagedAppointment
    {
        $profile = $this->tenants->profile($tenantId);
        $appointment = Appointment::query()->with('items')->find($appointmentId);

        if ($profile === null || ! $appointment instanceof Appointment) {
            return null;
        }

        $items = $appointment->items->sortBy('position');
        $main = $items->first(static fn (AppointmentItem $item): bool => $item->kind !== ServiceKind::Addon);

        if (! $main instanceof AppointmentItem) {
            return null;
        }

        $startsAt = $appointment->starts_at->toImmutable();

        return new ManagedAppointment(
            id: $appointment->id,
            publicId: $appointment->public_id,
            clientId: $appointment->client_id,
            status: $appointment->status,
            startsAt: $startsAt,
            endsAt: $appointment->ends_at->toImmutable(),
            serviceId: $main->service_id,
            serviceName: $main->name_snapshot,
            addons: array_values($items
                ->filter(static fn (AppointmentItem $item): bool => $item->kind === ServiceKind::Addon)
                ->map(static fn (AppointmentItem $item): array => ['id' => $item->service_id, 'name' => $item->name_snapshot])
                ->all()),
            staffId: $appointment->staff_id,
            staffName: $this->tenants->staffMember($appointment->staff_id)?->displayName,
            durationMin: $appointment->total_duration_min,
            priceAmount: $appointment->total_price_amount,
            tenantName: $profile->name,
            tenantSlug: $profile->slug,
            isStudio: $profile->mode === TenantMode::Studio,
            timezone: $profile->timezone,
            currency: $profile->currency,
            contacts: $profile->contacts,
            canChange: $appointment->status->occupiesSlot() && $startsAt->greaterThan(CarbonImmutable::now()),
        );
    }
}
