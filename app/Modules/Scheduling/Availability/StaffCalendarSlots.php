<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\CalendarSlots;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\GridService;
use App\Modules\Scheduling\Data\GridSlot;
use App\Modules\Scheduling\Data\SlotGridDay;
use App\Modules\Scheduling\Data\StaffSlotGrid;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\NotOfferedReason;
use App\Modules\Scheduling\Enums\OnlineBooking;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Scheduling\Support\EffectiveRules;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;
use App\Platform\Support\LocalDateRange;
use Carbon\CarbonImmutable;

/**
 * Сітка слотів дня для застосунку майстра (GET /api/v1/calendar/slots, задача 1.4.13, арх. 7.24).
 *
 * Слоти не рахуються окремо: це вікна того самого рушія, що й для сторінки запису (AvailabilityEngine через
 * AvailabilityCache), з аудиторією STAFF — усі моменти, з яких вміщується еталонна послуга, з recommended і причиною
 * (NotOfferedReason), тобто з тими самими фільтрами мінімального часу, горизонту й ущільнення за правилами дати.
 * Зверху — те, що рушій навмисно не враховує (арх. 6.8): чи може клієнт обрати цього майстра й цю послугу
 * (BookingTargets з аудиторією CLIENT, як сторінка запису) і чи відкрита сторінка запису тенанта взагалі (правила
 * запису й опублікований текст згоди, як BookingPage::isBookable()). Тому множина відкритих слотів дорівнює вікнам
 * публічного GET /availability/slots для того самого майстра й тієї самої послуги.
 *
 * Еталонна послуга (сітка не знає, на що запишеться клієнт): обрана в запиті (service, addons) або в кожного майстра
 * своя — найкоротша з онлайн-записом серед тих, які він виконує (тривалість — як у нього, рівні — за position);
 * немає жодної з онлайн-записом — найкоротша з решти (тоді онлайн-запис service_not_online). «Відкритий» означає
 * «клієнт може записатися на цей час хоча б на цю послугу»; на довшу послугу клієнт може бачити менше часу.
 *
 * Працює в транзакції тенанта (middleware tenant.token).
 */
final readonly class StaffCalendarSlots
{
    public function __construct(
        private SelectionCatalog $catalog,
        private ServiceDirectory $services,
        private BookingTargets $targets,
        private AvailabilityCache $cache,
        private EffectiveRules $rules,
        private ConsentTexts $consents,
    ) {}

    /**
     * @param  list<StaffMember>  $staff  майстри в порядку показу
     * @param  list<string>  $addonIds
     *
     * @throws InvalidSelection обрана послуга чи додаткові не підходять для запису (поле service чи addons)
     */
    public function build(TenantProfile $tenant, LocalDateRange $range, array $staff, ?string $serviceId, array $addonIds, CarbonImmutable $now): CalendarSlots
    {
        [$from, $to] = [$range->from->toDateString(), $range->to->toDateString()];
        $asOf = AvailabilityCache::nextMinute($now);
        $staffIds = array_map(static fn (StaffMember $member): string => $member->id, $staff);
        [$references, $addonIds] = $serviceId === null
            ? [$this->defaultReferences($staffIds), []]
            : $this->requestedReferences($serviceId, $addonIds, $staffIds);
        // Сторінка запису тенанта недоступна без правил запису чи тексту згоди — тоді жоден слот не відкритий.
        $pageAvailable = $this->rules->timeline($from, $to) !== null && $this->consents->currentForBooking($tenant->id) !== null;
        $grids = [];

        foreach ($staff as $member) {
            $services = $references[$member->id] ?? null;
            $online = $this->onlineBooking($pageAvailable, $member, $services, $addonIds, $from, $to);

            if ($services === null) {
                $grids[] = new StaffSlotGrid($member->id, $online, null, array_map(
                    static fn (string $date): SlotGridDay => new SlotGridDay($date, null, []),
                    $range->dates(),
                ));

                continue;
            }

            $days = $this->cache->slots(new AvailabilityQuery(
                staffId: $member->id,
                serviceId: $services[0]->id,
                from: $from,
                to: $to,
                audience: Audience::Staff,
                now: $asOf,
                addonIds: $addonIds,
            ));

            $grids[] = new StaffSlotGrid(
                $member->id,
                $online,
                new GridService($services[0]->id, $services[0]->name, array_sum(array_map(static fn (ServiceDetails $s): int => $s->durationMin, $services))),
                self::days($range, $days, $member->id, $online),
            );
        }

        return new CalendarSlots(
            from: $from,
            to: $to,
            timezone: $tenant->timezone,
            calendarVersion: $tenant->calendarVersion,
            asOf: $asOf,
            serviceId: $serviceId,
            addonIds: $addonIds,
            staff: $grids,
        );
    }

    /**
     * Кожна дата періоду: дні рушія (для STAFF він повертає всі дати, поки майстер виконує вибір) або порожні.
     *
     * @param  list<DaySlots>  $days
     * @return list<SlotGridDay>
     */
    private static function days(LocalDateRange $range, array $days, string $staffId, OnlineBooking $online): array
    {
        $byDate = [];

        foreach ($days as $day) {
            $byDate[$day->date] = $day;
        }

        $result = [];

        foreach ($range->dates() as $date) {
            $day = $byDate[$date] ?? null;

            if ($day === null || ! isset($day->specs[$staffId])) {
                $result[] = new SlotGridDay($date, null, []);

                continue;
            }

            $slots = [];

            foreach ($day->slots as $slot) {
                $option = $slot->staff[0];
                $reason = $option->recommended ? null : $option->notOfferedReason;

                // Онлайн-запис вимкнено — не відкритий жоден слот, що ще не минув.
                if ($online !== OnlineBooking::Enabled && $reason !== NotOfferedReason::Past) {
                    $reason = NotOfferedReason::OnlineBookingOff;
                }

                $slots[] = new GridSlot($slot->start, $day->endOf($slot), $reason === null, $reason);
            }

            $result[] = new SlotGridDay($date, $day->steps[$staffId] ?? null, $slots);
        }

        return $result;
    }

    /**
     * Типова еталонна послуга кожного майстра: найкоротша (як у нього) з онлайн-записом серед тих, які він виконує;
     * якщо таких немає — найкоротша з решти активних основних послуг і комбо. Рівні — за порядком послуг (position).
     *
     * @param  list<string>  $staffIds
     * @return array<string, list<ServiceDetails>> майстер → [послуга так, як її виконує він]; немає ключа — жодної
     */
    private function defaultReferences(array $staffIds): array
    {
        $performed = $staffIds === [] ? [] : $this->catalog->performedMains($this->services->mainServices(), $staffIds);
        $references = [];

        foreach ($performed as $staffId => $own) {
            $online = array_values(array_filter($own, static fn (ServiceDetails $s): bool => $s->isBookableOnline));
            $shortest = null;

            foreach ($online !== [] ? $online : $own as $service) {
                if ($shortest === null || $service->durationMin < $shortest->durationMin) {
                    $shortest = $service;
                }
            }

            if ($shortest !== null) {
                $references[$staffId] = [$shortest];
            }
        }

        return $references;
    }

    /**
     * Послуга з запиту: перевірка вибору — та сама, що для вікон майстра (SelectionCatalog, аудиторія STAFF).
     *
     * @param  list<string>  $addonIds
     * @param  list<string>  $staffIds
     * @return array{array<string, list<ServiceDetails>>, list<string>} майстри, що виконують увесь вибір (основна
     *                                                                  першою, далі додаткові), і додаткові в порядку послуги
     *
     * @throws InvalidSelection
     */
    private function requestedReferences(string $serviceId, array $addonIds, array $staffIds): array
    {
        $selection = $this->catalog->load(Audience::Staff, $serviceId, $addonIds);

        return [
            $staffIds === [] ? [] : $this->catalog->performedBy($selection, $staffIds),
            array_map(static fn (ServiceDetails $addon): string => $addon->id, $selection->addons),
        ];
    }

    /**
     * Чи пропонує сторінка запису цього майстра з цим вибором: та сама перевірка вибору, що для вікон сторінки
     * (BookingTargets, аудиторія CLIENT).
     *
     * @param  list<ServiceDetails>|null  $services
     * @param  list<string>  $addonIds
     */
    private function onlineBooking(bool $pageAvailable, StaffMember $member, ?array $services, array $addonIds, string $from, string $to): OnlineBooking
    {
        if (! $pageAvailable) {
            return OnlineBooking::BookingPageUnavailable;
        }

        if (! $member->isActive || ! $member->isBookable) {
            return OnlineBooking::StaffDisabled;
        }

        if ($services === null) {
            return OnlineBooking::ServiceNotOnline;
        }

        try {
            $this->targets->resolve(Audience::Client, $services[0]->id, $addonIds, $member->id, $from, $to);
        } catch (InvalidSelection) {
            return OnlineBooking::ServiceNotOnline;
        }

        return OnlineBooking::Enabled;
    }
}
