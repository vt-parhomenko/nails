<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\ClientDays;
use App\Modules\Scheduling\Data\ClientSlots;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Вікна для сторінки запису (аудиторія CLIENT, арх. 6.1, 7.5): дні з вікнами для календаря й вікна дня.
 *
 * Послуга — одна основна, на яку клієнт може записатися онлайн; майстер — вказаний або єдиний, що приймає онлайн-запис
 * (соло), і він цю послугу виконує (staff_services). Інакше — 422 з помилкою поля: календар не має мовчки показувати
 * порожнечу через неправильний запит.
 * Рахує AvailabilityEngine у транзакції тенанта запиту (tenant.slug), без кешу (кеш — 1.2.4).
 */
#[Scoped]
final readonly class ClientAvailability
{
    public function __construct(
        private TenantContext $context,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
        private AvailabilityEngine $engine,
    ) {}

    public function days(string $serviceId, ?string $staffId, string $from, string $to): ClientDays
    {
        [$service, $staff] = $this->target($serviceId, $staffId);
        $days = $this->engine->slots($this->query($service, $staff, $from, $to));

        return new ClientDays(
            serviceId: $service->id,
            staffId: $staff->id,
            timezone: $this->timezone(),
            from: $from,
            to: $to,
            dates: array_values(array_map(
                static fn (DaySlots $day): string => $day->date,
                array_filter($days, static fn (DaySlots $day): bool => $day->starts !== []),
            )),
        );
    }

    public function slots(string $serviceId, ?string $staffId, string $date): ClientSlots
    {
        [$service, $staff] = $this->target($serviceId, $staffId);
        // Дата поза горизонтом чи в минулому — порожній список днів, тобто вікон немає.
        $day = $this->engine->slots($this->query($service, $staff, $date, $date))[0] ?? null;
        $profile = $this->tenants->profile($this->context->requireTenantId()) ?? throw new LogicException('The tenant is not visible.');

        return new ClientSlots(
            serviceId: $service->id,
            staffId: $staff->id,
            timezone: $profile->timezone,
            date: $date,
            durationMin: $day === null ? $service->durationMin : $day->spec->durationMin,
            priceAmount: $day === null ? $service->priceAmount : $day->spec->priceAmount,
            currency: $profile->currency,
            starts: $day === null ? [] : $day->starts,
        );
    }

    /**
     * @return array{ServiceDetails, StaffMember}
     */
    private function target(string $serviceId, ?string $staffId): array
    {
        $service = $this->services->find($serviceId);

        if ($service === null || ! $service->canBeBookedByClients()) {
            throw ValidationException::withMessages(['service' => __('booking.service_unavailable')]);
        }

        $staff = $this->tenants->staffForClientBooking($staffId);

        if ($staff === null) {
            throw ValidationException::withMessages(['staff' => __($staffId === null ? 'booking.staff_required' : 'booking.staff_unavailable')]);
        }

        // Ціна й тривалість — як у цього майстра (staff_services); послугу, якої він не виконує, не пропонуємо.
        $service = $this->services->forStaff($service->id, $staff->id)
            ?? throw ValidationException::withMessages(['staff' => __('booking.staff_does_not_perform')]);

        return [$service, $staff];
    }

    private function query(ServiceDetails $service, StaffMember $staff, string $from, string $to): AvailabilityQuery
    {
        return new AvailabilityQuery(
            staffId: $staff->id,
            serviceId: $service->id,
            from: $from,
            to: $to,
            audience: Audience::Client,
            now: CarbonImmutable::now(),
        );
    }

    private function timezone(): string
    {
        return $this->tenants->timezone($this->context->requireTenantId()) ?? throw new LogicException('The tenant is not visible.');
    }
}
