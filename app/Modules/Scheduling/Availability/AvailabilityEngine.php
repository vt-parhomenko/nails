<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Booking\Contracts\StaffOccupancy;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\EffectiveBookingRules;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Data\Slot;
use App\Modules\Scheduling\Data\StaffSlot;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\NotOfferedReason;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Scheduling\Support\EffectiveRules;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use InvalidArgumentException;

/**
 * Алгоритм вільних слотів, повна версія (арх. 6.1–6.4, задача 1.2.4; v0 — 1.1.5, арх. 6.7).
 *
 * Для кожної дати й кожного майстра-кандидата:
 * 1. правила дати (EffectiveRules: дефолт із періодом — буфери, крок, мінімальний час, горизонт, ущільнення,
 *    allow_any_staff) і serviceSpec майстра: основна послуга чи комбо + додаткові, тривалість і ціна — як у цього
 *    майстра (staff_services), буфери — з основної послуги, інакше з правил дати;
 * 2. робочий час (EffectiveSchedule: шаблон із винятками) і зайнятості активних записів, крім запису, що
 *    переноситься (exclude_appointment_id);
 * 3. кандидати сітки (SlotGrid: перезапуск від кожного вільного проміжку, «хвіст впритул»), gap кожного з них
 *    (Compaction) і вікна, які бачить клієнт: після мінімального часу (і в межах горизонту) — ущільнені до N
 *    найближчих до записів, якщо ущільнення увімкнено на цю дату;
 * 4. CLIENT отримує лише ці вікна; STAFF — усі кандидати з прапорцем recommended (бачать клієнти) і причиною, чому
 *    вікно не recommended (минуле, мінімальний час, горизонт, ущільнення — задача 1.4.13): на майстра мінімальний
 *    час, горизонт і ущільнення не діють.
 * Далі вікна всіх кандидатів зливаються за часом (mergeByTime): кожен момент один раз, з майстрами в порядку
 * призначення (арх. 6.4): менший gap → менше заброньованих хвилин того дня → staff.position.
 *
 * «Будь-який майстер» (staffId = null) — усі активні майстри, що виконують вибір (для CLIENT — ще й приймають
 * онлайн-запис), у кожного своє ущільнення; для CLIENT — лише на датах з allow_any_staff. Режим тенанта й вибір
 * майстра клієнтом перевіряє BookingTargets до рушія.
 *
 * Працює в транзакції тенанта (TenantDb::run або middleware tenant.*), рахує з БД без кешу: так його викликає
 * повторна перевірка запису під lock (арх. 6.5). Кеш для показу вікон — AvailabilityCache.
 */
#[Scoped]
final class AvailabilityEngine implements Availability
{
    /** Найдовший діапазон дат одного запиту: захист від запитів на роки вперед. */
    public const int MAX_DAYS = 93;

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDirectory $tenants,
        private readonly SelectionCatalog $catalog,
        private readonly StaffOccupancy $occupancy,
        private readonly EffectiveSchedule $schedule,
        private readonly EffectiveRules $rules,
        private readonly SlotGrid $grid,
    ) {}

    public function candidates(AvailabilityQuery $query): array
    {
        $this->context->requireTenantId();

        try {
            $selection = $this->catalog->load($query->audience, $query->serviceId, $query->addonIds);
        } catch (InvalidSelection) {
            return [];
        }

        return array_keys($this->performers($query, $selection));
    }

    public function slots(AvailabilityQuery $query): array
    {
        $tenantId = $this->context->requireTenantId();
        [$from, $to] = $this->dateRange($query);

        $timezone = $this->tenants->timezone($tenantId);
        $rules = $this->rules->timeline($from->toDateString(), $to->toDateString());

        if ($timezone === null || $rules === null) {
            return [];
        }

        try {
            $selection = $this->catalog->load($query->audience, $query->serviceId, $query->addonIds);
        } catch (InvalidSelection) {
            return [];
        }

        // Майстер → послуги вибору так, як їх виконує він; порядок — staff.position.
        $performers = $this->performers($query, $selection);

        if ($performers === []) {
            return [];
        }

        $isClient = $query->audience === Audience::Client;
        $today = self::date($query->now->setTimezone($timezone)->toDateString());

        if ($isClient) {
            // Для клієнта — від сьогоднішньої дати тенанта; далі найбільшого горизонту (дефолт чи період) — нічого.
            $from = $from->max($today);
            $to = $to->min($today->addDays($rules->maxHorizonDays()));
        }

        if ($from->greaterThan($to)) {
            return [];
        }

        $staffIds = array_keys($performers);
        $positions = array_flip($staffIds);
        $dates = EffectiveSchedule::dates($from->toDateString(), $to->toDateString());
        $plans = $this->schedule->dayPlans($staffIds, $dates, $timezone);
        $occupied = $this->occupied($staffIds, $from, $to, $timezone, $query->excludeAppointmentId);
        $result = [];

        foreach ($dates as $date) {
            // Ефективні правила саме цієї дати: дефолт і період, що її містить (арх. 4.4, задача 1.2.3).
            $dayRules = $rules->for($date);
            $withinHorizon = $date >= $today->toDateString()
                && $date <= $today->addDays($dayRules->horizonDays)->toDateString();

            // Горизонт — за правилами дати: дата за ним клієнту не повертається, навіть якщо пізніші дати
            // іншого періоду ще в межах свого горизонту.
            if ($isClient && ! $withinHorizon) {
                continue;
            }

            $midnight = CarbonImmutable::parse($date, $timezone);
            [$dayStart, $dayEnd] = [$midnight->getTimestamp(), $midnight->addDay()->getTimestamp()];
            // «Будь-який вільний» для клієнта — лише на датах, де його дозволено (allow_any_staff, арх. 6.4).
            $offered = ! ($isClient && $query->isAnyStaff() && ! $dayRules->allowAnyStaff);
            $specs = [];
            $steps = [];
            $days = [];

            foreach ($performers as $staffId => $services) {
                $spec = self::spec($services, $dayRules);
                $specs[$staffId] = $spec;
                // NULL — вікна впритул: крок дорівнює всьому, що займає запис (арх. 6.2).
                $steps[$staffId] = $dayRules->slotStepMinutes ?? ($spec->durationMin + $spec->bufferBeforeMin + $spec->bufferAfterMin);

                if ($offered) {
                    $days[$staffId] = $this->staffDay(
                        $plans[$staffId][$date]['work'] ?? [],
                        $occupied[$staffId] ?? [],
                        $spec,
                        $steps[$staffId],
                        $dayRules,
                        $query,
                        $withinHorizon,
                        [$dayStart, $dayEnd],
                    );
                }
            }

            $result[] = new DaySlots($date, $specs, self::mergeByTime($days, $positions), $steps);
        }

        return $result;
    }

    public function serviceSpec(AvailabilityQuery $query): ?ServiceSpec
    {
        $this->context->requireTenantId();

        if ($query->staffId === null) {
            throw new InvalidArgumentException('serviceSpec() needs a staff member.');
        }

        $date = self::date($query->from)->toDateString();
        $rules = $this->rules->timeline($date, $date);

        if ($rules === null) {
            return null;
        }

        try {
            $selection = $this->catalog->load($query->audience, $query->serviceId, $query->addonIds);
        } catch (InvalidSelection) {
            return null;
        }

        $services = $this->performers($query, $selection)[$query->staffId] ?? null;

        return $services === null ? null : self::spec($services, $rules->for($date));
    }

    public function withinWorkingHours(string $staffId, CarbonImmutable $start, int $durationMin): bool
    {
        $tenantId = $this->context->requireTenantId();
        $timezone = $this->tenants->timezone($tenantId);

        if ($timezone === null || $durationMin < 1) {
            return false;
        }

        $date = $start->setTimezone($timezone)->toDateString();
        $next = self::date($date)->addDay()->toDateString();
        $plans = $this->schedule->dayPlans([$staffId], [$date, $next], $timezone);
        $work = Intervals::union([...$plans[$staffId][$date]['work'] ?? [], ...$plans[$staffId][$next]['work'] ?? []]);
        [$lo, $hi] = [$start->getTimestamp(), $start->getTimestamp() + $durationMin * 60];

        foreach ($work as [$from, $to]) {
            if ($from <= $lo && $hi <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * Вікна одного майстра на одну дату.
     *
     * @param  list<array{int, int}>  $work
     * @param  list<array{int, int}>  $occupied  зайнятості майстра на весь діапазон (з запасом у добу)
     * @param  int  $step  крок сітки, хв (DaySlots::$steps)
     * @param  array{int, int}  $day  межі локальної доби в UTC
     * @return array{slots: list<array{int, bool, int|null, NotOfferedReason|null}>, booked: int} [початок, recommended, gap, причина] і заброньовані хвилини дня
     */
    private function staffDay(array $work, array $occupied, ServiceSpec $spec, int $step, EffectiveBookingRules $rules, AvailabilityQuery $query, bool $withinHorizon, array $day): array
    {
        // Зайнятості цієї доби: від них рахуються gap, ущільнення («день без записів») і навантаження майстра.
        $today = array_values(array_filter($occupied, static fn (array $b): bool => $b[0] < $day[1] && $b[1] > $day[0]));
        $booked = intdiv(array_sum(array_map(static fn (array $b): int => min($b[1], $day[1]) - max($b[0], $day[0]), $today)), 60);

        if ($work === []) {
            return ['slots' => [], 'booked' => $booked];
        }

        $starts = $this->grid->candidates($work, $occupied, $spec, $step);
        $gaps = Compaction::gaps($starts, $today, $work, $spec);

        // Що бачить клієнт: мінімальний час до запису, потім ущільнення (інакше всі N вікон могли б опинитися в
        // минулому, арх. 6.2) — за правилами цієї дати.
        $now = $query->now->getTimestamp();
        $earliest = $now + $rules->minLeadMinutes * 60;
        $eligible = $withinHorizon ? array_values(array_filter($starts, static fn (int $t): bool => $t >= $earliest)) : [];
        $visible = $rules->compactionEnabled ? Compaction::compact($eligible, $gaps, $rules->compactionSlots) : $eligible;

        if ($query->audience === Audience::Client) {
            return ['slots' => array_map(static fn (int $t): array => [$t, true, $gaps[$t], null], $visible), 'booked' => $booked];
        }

        $recommended = array_flip($visible);
        // Для майстра — ще й на якому кроці вікно відпало для клієнта (сітка слотів дня, задача 1.4.13): ті самі
        // фільтри, що вище, тож причина ніколи не розходиться з recommended.
        $reason = static fn (int $t): ?NotOfferedReason => match (true) {
            isset($recommended[$t]) => null,
            $t < $now => NotOfferedReason::Past,
            ! $withinHorizon => NotOfferedReason::BeyondHorizon,
            $t < $earliest => NotOfferedReason::MinLead,
            default => NotOfferedReason::Compaction,
        };

        return ['slots' => array_map(static fn (int $t): array => [$t, isset($recommended[$t]), $gaps[$t], $reason($t)], $starts), 'booked' => $booked];
    }

    /**
     * mergeByTime (арх. 6.2, 6.4): кожен момент один раз, майстри — у порядку призначення.
     *
     * @param  array<string, array{slots: list<array{int, bool, int|null, NotOfferedReason|null}>, booked: int}>  $days
     * @param  array<string, int>  $positions
     * @return list<Slot>
     */
    private static function mergeByTime(array $days, array $positions): array
    {
        $byTime = [];

        foreach ($days as $staffId => $day) {
            foreach ($day['slots'] as [$start, $recommended, $gap, $reason]) {
                $byTime[$start][] = [
                    'rank' => [$gap ?? PHP_INT_MAX, $day['booked'], $positions[$staffId]],
                    'slot' => new StaffSlot((string) $staffId, $recommended, $gap, $reason),
                ];
            }
        }

        ksort($byTime);
        $slots = [];

        foreach ($byTime as $start => $options) {
            usort($options, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
            $slots[] = new Slot(
                CarbonImmutable::createFromTimestampUTC($start),
                array_map(static fn (array $option): StaffSlot => $option['slot'], $options),
            );
        }

        return $slots;
    }

    /**
     * Майстри-кандидати, що виконують весь вибір, у порядку staff.position.
     *
     * @return array<string, list<ServiceDetails>>
     */
    private function performers(AvailabilityQuery $query, Selection $selection): array
    {
        $staffIds = array_map(static fn (StaffMember $staff): string => $staff->id, $this->eligibleStaff($query));

        return $staffIds === [] ? [] : $this->catalog->performedBy($selection, $staffIds);
    }

    /**
     * @return list<StaffMember>
     */
    private function eligibleStaff(AvailabilityQuery $query): array
    {
        $isClient = $query->audience === Audience::Client;
        $eligible = static fn (StaffMember $staff): bool => $staff->isActive && (! $isClient || $staff->isBookable);

        if ($query->staffId !== null) {
            $staff = $this->tenants->staffMember($query->staffId);

            return $staff !== null && $eligible($staff) ? [$staff] : [];
        }

        return array_values(array_filter(
            $this->tenants->activeStaff(),
            static fn (StaffMember $staff): bool => $eligible($staff) && ($query->anyOf === null || in_array($staff->id, $query->anyOf, true)),
        ));
    }

    /**
     * @param  list<ServiceDetails>  $services  основна чи комбо першою, далі додаткові (як їх виконує майстер)
     */
    private static function spec(array $services, EffectiveBookingRules $rules): ServiceSpec
    {
        $main = $services[0];

        return new ServiceSpec(
            durationMin: array_sum(array_map(static fn (ServiceDetails $s): int => $s->durationMin, $services)),
            bufferBeforeMin: $main->bufferBeforeMin ?? $rules->defaultBufferBeforeMin,
            bufferAfterMin: $main->bufferAfterMin ?? $rules->defaultBufferAfterMin,
            priceAmount: array_sum(array_map(static fn (ServiceDetails $s): int => $s->priceAmount, $services)),
            services: $services,
        );
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable} дати як північ UTC (лише календарні дні, без часу)
     */
    private function dateRange(AvailabilityQuery $query): array
    {
        $from = self::date($query->from);
        $to = self::date($query->to);

        if ($to->lessThan($from) || $from->diffInDays($to) >= self::MAX_DAYS) {
            throw new InvalidArgumentException('Availability range must be 1..'.self::MAX_DAYS.' days.');
        }

        return [$from, $to];
    }

    /**
     * Календарна дата як північ UTC: так дати порівнюються й перебираються без впливу переходів на літній час.
     */
    private static function date(string $date): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');

        if ($parsed === null || $parsed->toDateString() !== $date) {
            throw new InvalidArgumentException("Availability dates must be Y-m-d, got [{$date}].");
        }

        return $parsed;
    }

    /**
     * Зайнятості на весь діапазон із запасом у добу з кожного боку: буфери сусідніх днів можуть заходити в цей.
     *
     * @param  list<string>  $staffIds
     * @return array<string, list<array{int, int}>>
     */
    private function occupied(array $staffIds, CarbonImmutable $from, CarbonImmutable $to, string $timezone, ?string $excludeAppointmentId): array
    {
        $windowStart = CarbonImmutable::parse($from->toDateString(), $timezone)->subDay();
        $windowEnd = CarbonImmutable::parse($to->toDateString(), $timezone)->addDays(2);
        $result = [];

        foreach ($this->occupancy->occupied($staffIds, $windowStart, $windowEnd, $excludeAppointmentId) as $staffId => $ranges) {
            $result[$staffId] = array_map(static fn ($range): array => [$range->start->getTimestamp(), $range->end->getTimestamp()], $ranges);
        }

        return $result;
    }
}
