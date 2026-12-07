<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\BookingTarget;
use App\Modules\Scheduling\Data\ClientDays;
use App\Modules\Scheduling\Data\ClientSlots;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\Slot;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Support\TimeRange;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Вікна для сторінки запису (аудиторія CLIENT, арх. 6.1, 7.5): дні з вікнами для календаря й вікна дня.
 *
 * Вибір — одна основна послуга чи комбо, на які клієнт може записатися онлайн, додаткові до неї й майстер: вказаний,
 * єдиний, що приймає онлайн-запис (соло), або «будь-який вільний» у студії (BookingTargets). Невідповідний вибір —
 * 422 з помилкою поля (service, addons, staff): календар не має мовчки показувати порожнечу через неправильний запит.
 * Рахує AvailabilityEngine через кеш доступності (AvailabilityCache) у транзакції тенанта запиту (tenant.slug).
 */
#[Scoped]
final readonly class ClientAvailability
{
    public function __construct(
        private TenantContext $context,
        private TenantDirectory $tenants,
        private BookingTargets $targets,
        private AvailabilityCache $cache,
    ) {}

    /**
     * @param  list<string>  $addonIds
     * @param  string|null  $excludeAppointmentId  перенесення: вікна без самого запису (арх. 6.2; /b/{code}, задача 1.3.3)
     */
    public function days(string $serviceId, array $addonIds, ?string $staffId, string $from, string $to, ?string $excludeAppointmentId = null): ClientDays
    {
        $target = $this->target($serviceId, $addonIds, $staffId, $from, $to);
        $days = $this->cache->slots($this->query($target, $from, $to, $excludeAppointmentId));

        return new ClientDays(
            serviceId: $target->service->id,
            addonIds: $target->addonIds(),
            staffId: $target->staff?->id,
            timezone: $this->timezone(),
            from: $from,
            to: $to,
            dates: array_values(array_map(
                static fn (DaySlots $day): string => $day->date,
                array_filter($days, static fn (DaySlots $day): bool => $day->slots !== []),
            )),
        );
    }

    /**
     * @param  list<string>  $addonIds
     * @param  string|null  $excludeAppointmentId  перенесення: вікна без самого запису (арх. 6.2; /b/{code}, задача 1.3.3)
     */
    public function slots(string $serviceId, array $addonIds, ?string $staffId, string $date, ?string $excludeAppointmentId = null): ClientSlots
    {
        $target = $this->target($serviceId, $addonIds, $staffId, $date, $date);
        // Дата поза горизонтом чи в минулому — порожній список днів, тобто вікон немає.
        $day = $this->cache->slots($this->query($target, $date, $date, $excludeAppointmentId))[0] ?? null;
        $profile = $this->tenants->profile($this->context->requireTenantId()) ?? throw new LogicException('The tenant is not visible.');
        [$durationMin, $priceAmount, $pricesVary] = $target->cheapest();

        return new ClientSlots(
            serviceId: $target->service->id,
            addonIds: $target->addonIds(),
            staffId: $target->staff?->id,
            timezone: $profile->timezone,
            date: $date,
            durationMin: $durationMin,
            priceAmount: $priceAmount,
            // «від»: ціна основної послуги чи однієї з додаткових «від» або в майстрів різні ціни (арх. 6.4).
            priceIsFrom: $pricesVary || array_any([$target->service, ...$target->addons], static fn (ServiceDetails $s): bool => $s->priceIsFrom),
            currency: $profile->currency,
            windows: $day === null ? [] : array_map(
                static fn (Slot $slot): TimeRange => new TimeRange($slot->start, $day->endOf($slot)),
                $day->slots,
            ),
        );
    }

    /**
     * @param  list<string>  $addonIds
     *
     * @throws ValidationException
     */
    private function target(string $serviceId, array $addonIds, ?string $staffId, string $from, string $to): BookingTarget
    {
        try {
            return $this->targets->resolve(Audience::Client, $serviceId, $addonIds, $staffId, $from, $to);
        } catch (InvalidSelection $e) {
            // Поля запиту вікон збігаються з частинами вибору: service, addons, staff.
            throw ValidationException::withMessages([$e->field->value => $e->getMessage()]);
        }
    }

    private function query(BookingTarget $target, string $from, string $to, ?string $excludeAppointmentId): AvailabilityQuery
    {
        return new AvailabilityQuery(
            staffId: $target->staff?->id,
            serviceId: $target->service->id,
            from: $from,
            to: $to,
            audience: Audience::Client,
            now: CarbonImmutable::now(),
            addonIds: $target->addonIds(),
            excludeAppointmentId: $excludeAppointmentId,
        );
    }

    private function timezone(): string
    {
        return $this->tenants->timezone($this->context->requireTenantId()) ?? throw new LogicException('The tenant is not visible.');
    }
}
