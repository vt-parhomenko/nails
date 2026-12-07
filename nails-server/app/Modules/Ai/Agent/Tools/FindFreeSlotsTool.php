<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Agent\Gaps;
use App\Modules\Ai\Agent\RelativeDateResolver;
use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\BookingTarget;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\StaffDay;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * find_free_slots (арх. 8.5.3, 6.2–6.3): вільні слоти для послуги (основна чи комбо першою, далі додаткові) або для
 * тривалості — аудиторія STAFF (усі вікна сітки, мінімальний час і ущільнення на майстра не діють) з прапорцем
 * recommended (★ — ці вікна бачать і клієнти). Рахує той самий рушій вікон, що й сторінка запису та GET /availability
 * (Scheduling\Contracts\Availability), тож слоти збігаються з ручним інтерфейсом. Частина доби — RelativeDateResolver
 * (6.3: after_lunch — від кінця обідньої перерви майстра на цю дату). Минулий час сьогодні не пропонується.
 *
 * Лише тривалість (duration_min без послуги): вільні проміжки робочого часу мінус перерви й записи з кроком 30 хв, без
 * правил і буферів послуги (recommended = false).
 */
final class FindFreeSlotsTool extends MasterTool
{
    public const int MAX_DAYS = 14;

    /** Крок для пошуку лише за тривалістю, хв. */
    private const int DURATION_STEP = 30;

    public function __construct(
        ToolKit $kit,
        private readonly BookingTargets $targets,
        private readonly Availability $availability,
        private readonly StaffCalendars $calendars,
        private readonly StaffAppointments $appointments,
    ) {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'find_free_slots';
    }

    public function description(): string
    {
        return 'Вільний час для запису: для послуги (service_refs: основна чи комбо першою, далі додаткові до неї) або лише тривалості (duration_min) на дату чи період до 14 днів, з частиною доби чи межами часу. Слот recommended=true — його бачать і клієнти на сторінці запису. Різні послуги — окремими викликами.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'service_refs' => $schema->array()->items($schema->string())->description('ref послуг з каталогу: основна чи комбо першою, далі додаткові до неї'),
            'duration_min' => $schema->integer()->min(5)->max(720)->description('Тривалість у хвилинах, якщо послугу не названо'),
            'date_from' => $schema->string()->description('Перша дата YYYY-MM-DD')->required(),
            'date_to' => $schema->string()->description('Остання дата YYYY-MM-DD включно; без неї — лише date_from'),
            'part_of_day' => $schema->string()->enum(RelativeDateResolver::PARTS_OF_DAY)->description('morning — до 12:00, day — 12–17, after_lunch — після обідньої перерви, evening — після 17:00'),
            'time_from' => $schema->string()->description('Не раніше HH:MM'),
            'time_to' => $schema->string()->description('Почати не пізніше HH:MM'),
            'master_ref' => $schema->string()->description('ref майстра студії (m1…) або «any» — будь-який вільний; лише для власниці студії'),
            'exclude_appointment_ref' => $schema->string()->description('a_ref запису, який переносимо: його час вважається вільним'),
            'limit' => $schema->integer()->min(1)->max(30)->description('Скільки слотів повернути (типово 10)'),
        ];
    }

    protected function statusText(array $arguments): ?string
    {
        $from = self::string($arguments, 'date_from', 10);

        return $from === null ? null : (string) __('agent.status.find_free_slots', ['date' => self::dateText($from)]);
    }

    protected function run(Connection $db, array $arguments): array
    {
        $range = $this->range($arguments, 'date_from', 'date_to', self::MAX_DAYS);
        $staffId = $this->staffFor($db, $arguments, allowAll: true);
        $part = self::string($arguments, 'part_of_day', 20);
        $timeFrom = $this->time($arguments, 'time_from', false);
        $timeTo = $this->time($arguments, 'time_to', false);
        $limit = self::int($arguments, 'limit', 10, 1, 30);
        $exclude = isset($arguments['exclude_appointment_ref']) && $arguments['exclude_appointment_ref'] !== ''
            ? $this->resolve($db, AgentRefType::Appointment, $arguments['exclude_appointment_ref'])
            : null;

        if ($part !== null && ! in_array($part, RelativeDateResolver::PARTS_OF_DAY, true)) {
            throw ToolError::invalid('part_of_day must be one of '.implode(', ', RelativeDateResolver::PARTS_OF_DAY));
        }

        $serviceIds = $this->serviceIds($db, $arguments['service_refs'] ?? null);

        if ($serviceIds === []) {
            $duration = self::int($arguments, 'duration_min', 0, 0, 720);

            return $duration < 5
                ? throw new ToolError('service_required', (string) __('agent.tools.service_required'))
                : $this->byDuration($db, $range, $staffId ?? $this->ctx()->member->staffId, $duration, $part, $timeFrom, $timeTo, $limit, $exclude);
        }

        try {
            $target = $this->targets->resolve(Audience::Staff, $serviceIds[0], array_slice($serviceIds, 1), $staffId, $range->from->toDateString(), $range->to->toDateString());
        } catch (InvalidSelection $e) {
            throw new ToolError('service_unavailable', (string) __('agent.tools.service_unavailable', ['details' => $e->getMessage()]));
        }

        $days = $this->availability->slots(new AvailabilityQuery(
            staffId: $target->staff?->id,
            serviceId: $target->service->id,
            from: $range->from->toDateString(),
            to: $range->to->toDateString(),
            audience: Audience::Staff,
            now: $this->ctx()->now,
            addonIds: $target->addonIds(),
            excludeAppointmentId: $exclude,
        ));

        return $this->slotsResult($db, $range, $target, $days, $part, $timeFrom, $timeTo, $limit);
    }

    /**
     * @param  list<DaySlots>  $days
     * @return array<string, mixed>
     */
    private function slotsResult(Connection $db, LocalDateRange $range, BookingTarget $target, array $days, ?string $part, ?string $timeFrom, ?string $timeTo, int $limit): array
    {
        $staffIds = array_map('strval', array_keys($target->performers)) ?: [$target->staff->id ?? $this->ctx()->member->staffId];
        $plans = $this->plans($range, $staffIds);
        $window = $this->bounds($plans[$staffIds[0]][$range->from->toDateString()] ?? null, $part, $timeFrom, $timeTo);
        $now = $this->ctx()->now->getTimestamp();
        $result = [];
        $left = $limit;
        $truncated = false;
        $duration = null;

        foreach ($days as $day) {
            if ($truncated) {
                break;
            }

            $slots = [];

            foreach ($day->slots as $slot) {
                $staffId = $slot->staffId();
                $minutes = $this->dates()->minutesOf($slot->start);
                $bounds = $this->bounds($plans[$staffId][$day->date] ?? null, $part, $timeFrom, $timeTo);
                $duration ??= $day->specs[$staffId]->durationMin ?? null;

                if ($slot->start->getTimestamp() < $now || $bounds === null || $minutes < $bounds[0] || $minutes >= $bounds[1]) {
                    continue;
                }

                if ($left === 0) {
                    $truncated = true;

                    break;
                }

                $slots[] = ['start' => $slot->start, 'recommended' => $slot->recommended(), 'staff' => $staffId];
                $left--;
            }

            $result[$day->date] = $slots;
        }

        $duration ??= $target->cheapest()[0];
        $serviceLabel = $target->service->name.($target->addons === [] ? '' : ' + '.implode(' + ', array_map(static fn ($a): string => $a->name, $target->addons)));
        $label = (string) __('agent.card.slots_label', ['service' => $serviceLabel, 'duration' => AgentText::duration($duration)]);
        $off = self::daysOff($plans, $staffIds, $range);
        $this->presentSlots($result, $label, $part, $window, $target, $range, $off);

        return array_filter([
            'service' => ['s_ref' => $this->ref($db, AgentRefType::Service, $target->service->id), 'name' => $target->service->name, 'duration_min' => $duration],
            'addons' => array_map(fn ($addon): array => ['s_ref' => $this->ref($db, AgentRefType::Service, $addon->id), 'name' => $addon->name], $target->addons) ?: null,
            'window' => $window === null ? null : ['from' => RelativeDateResolver::clock($window[0]), 'to' => RelativeDateResolver::clock($window[1])],
            'days' => $this->daysResult($db, $result, $off),
            'truncated' => $truncated ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    private function byDuration(Connection $db, LocalDateRange $range, string $staffId, int $duration, ?string $part, ?string $timeFrom, ?string $timeTo, int $limit, ?string $exclude): array
    {
        $tz = $this->ctx()->timezone();
        $plans = $this->plans($range, [$staffId]);
        $digests = $this->appointments->digests($this->ctx()->member, new AppointmentDigestQuery(
            from: $range->startsAt($tz)->subDay(),
            to: $range->endsAt($tz),
            staffId: $staffId,
            limit: AppointmentDigestQuery::MAX_LIMIT,
        ));
        $busy = array_map(static fn (AppointmentDigest $a): array => [
            $a->startsAt->getTimestamp() - $a->bufferBeforeMin * 60,
            $a->endsAt->getTimestamp() + $a->bufferAfterMin * 60,
        ], array_values(array_filter($digests, static fn (AppointmentDigest $a): bool => $a->status->occupiesSlot() && $a->id !== $exclude)));
        $now = $this->ctx()->now->getTimestamp();
        $result = [];
        $left = $limit;
        $truncated = false;
        $window = $this->bounds($plans[$staffId][$range->from->toDateString()] ?? null, $part, $timeFrom, $timeTo);

        foreach ($range->dates() as $date) {
            if ($truncated) {
                break;
            }

            $plan = $plans[$staffId][$date] ?? null;
            $bounds = $this->bounds($plan, $part, $timeFrom, $timeTo);
            $slots = [];

            if ($plan === null || $bounds === null) {
                $result[$date] = [];

                continue;
            }

            $midnight = $this->dates()->at($date, '00:00')->getTimestamp();
            $free = Gaps::subtract(Gaps::subtract($this->stamps($plan->work), $this->stamps($plan->breaks)), $busy);

            foreach ($free as [$start, $end]) {
                for ($at = $start; $at + $duration * 60 <= $end; $at += self::DURATION_STEP * 60) {
                    $minutes = $this->dates()->minutesOf(CarbonImmutable::createFromTimestampUTC($at));

                    if ($at < $now || $minutes < $bounds[0] || $minutes >= $bounds[1] || $at < $midnight) {
                        continue;
                    }

                    if ($left === 0) {
                        $truncated = true;

                        break 2;
                    }

                    $slots[] = ['start' => CarbonImmutable::createFromTimestampUTC($at), 'recommended' => false, 'staff' => $staffId];
                    $left--;
                }
            }

            $result[$date] = $slots;
        }

        $label = AgentText::duration($duration);
        $off = self::daysOff($plans, [$staffId], $range);
        $this->presentSlots($result, $label, $part, $window, null, $range, $off);

        return array_filter([
            'duration_min' => $duration,
            'window' => $window === null ? null : ['from' => RelativeDateResolver::clock($window[0]), 'to' => RelativeDateResolver::clock($window[1])],
            'days' => $this->daysResult($db, $result, $off),
            'truncated' => $truncated ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, list<array{start: CarbonImmutable, recommended: bool, staff: string}>>  $days
     * @param  list<string>  $off  дати без робочого часу
     * @return list<array<string, mixed>>
     */
    private function daysResult(Connection $db, array $days, array $off): array
    {
        $result = [];

        foreach ($days as $date => $slots) {
            $result[] = array_filter([
                'date' => (string) $date,
                'weekday' => AgentText::weekdayShort(CarbonImmutable::parse((string) $date, 'UTC')->dayOfWeekIso),
                'day_off' => in_array((string) $date, $off, true) ?: null,
                'slots' => array_map(fn (array $slot): array => array_filter([
                    'time' => $this->clock($slot['start']),
                    'recommended' => $slot['recommended'],
                    'master_ref' => $this->masterRef($db, $slot['staff']),
                ], static fn (mixed $value): bool => $value !== null), $slots),
            ], static fn (mixed $value): bool => $value !== null);
        }

        return $result;
    }

    /**
     * Дати періоду, коли жоден із майстрів не працює (вихідний за графіком чи винятком).
     *
     * @param  array<string, array<string, StaffDay>>  $plans
     * @param  list<string>  $staffIds
     * @return list<string>
     */
    private static function daysOff(array $plans, array $staffIds, LocalDateRange $range): array
    {
        return array_values(array_filter($range->dates(), static function (string $date) use ($plans, $staffIds): bool {
            foreach ($staffIds as $staffId) {
                if (($plans[$staffId][$date]->work ?? []) !== []) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Блоки slot_chips картки відповіді: по одному на дату (арх. 8.5.4, 8.5.7 сценарій 2). Тап на чип відкриває швидкий
     * запис у застосунку, тож чип несе момент, майстра й послуги.
     *
     * Заголовок «після 14:00» — від кінця обідньої перерви першої дати; у вихідний її немає — «після обіду», а блок дати
     * каже «вихідний».
     *
     * @param  array<string, list<array{start: CarbonImmutable, recommended: bool, staff: string}>>  $days
     * @param  array{int, int}|null  $window
     * @param  list<string>  $off  дати без робочого часу
     */
    private function presentSlots(array $days, string $label, ?string $part, ?array $window, ?BookingTarget $target, LocalDateRange $range, array $off): void
    {
        $single = $range->days() === 1;
        $partText = match (true) {
            $part === 'after_lunch' && $window !== null => (string) __('agent.parts_of_day.after_lunch', ['time' => RelativeDateResolver::clock($window[0])]),
            $part === 'after_lunch' => (string) __('agent.parts_of_day.after_lunch_any'),
            $part !== null => (string) __('agent.parts_of_day.'.$part),
            default => null,
        };
        $first = $range->from->toDateString();
        $title = $partText === null
            ? (string) __('agent.card.title_slots_day', ['date' => AgentText::date($first, true).($single ? '' : ' — '.AgentText::date($range->to->toDateString()))])
            : (string) __('agent.card.title_slots', ['date' => AgentText::date($first, true).($single ? '' : ' — '.AgentText::date($range->to->toDateString())), 'part' => $partText]);

        foreach ($days as $date => $slots) {
            $dayOff = in_array((string) $date, $off, true);
            $dayLabel = $single ? $label : AgentText::date((string) $date, true).' · '.$label;
            $dayLabel = $dayOff ? (string) __('agent.card.day_off_label', ['label' => $dayLabel]) : $dayLabel;
            $mark = (string) __('agent.card.recommended_mark');
            $times = array_map(fn (array $slot): string => $this->clock($slot['start']).($slot['recommended'] ? $mark : ''), $slots);

            if ($slots === [] && ! $single) {
                continue;
            }

            $this->present([
                'type' => 'slot_chips',
                'label' => $dayLabel,
                'date' => (string) $date,
                'service_id' => $target?->service->id,
                'addon_ids' => $target?->addonIds() ?? [],
                'slots' => array_map(fn (array $slot): array => [
                    'time' => $this->clock($slot['start']),
                    'start' => $slot['start']->setTimezone($this->ctx()->timezone())->toIso8601String(),
                    'recommended' => $slot['recommended'],
                    'staff_id' => $slot['staff'],
                ], $slots),
                'fallback_text' => match (true) {
                    $slots !== [] => $dayLabel.': '.implode(', ', $times),
                    // Порожній блок буває лише в картці однієї дати (порожні дати періоду пропущено вище).
                    $dayOff => (string) __('agent.card.day_off_slots', ['label' => $label]),
                    default => (string) __('agent.card.no_slots', ['label' => $dayLabel]),
                },
            ], $title);
        }
    }

    /**
     * Межі початку слота в хвилинах від півночі: частина доби на цю дату і time_from/time_to; null — день без роботи
     * (коли задано частину доби) чи порожнє вікно.
     *
     * @return array{int, int}|null
     */
    private function bounds(?StaffDay $plan, ?string $part, ?string $timeFrom, ?string $timeTo): ?array
    {
        [$from, $to] = [0, 24 * 60];

        if ($part !== null) {
            if ($plan === null) {
                return null;
            }

            $window = $this->dates()->partOfDay($part, $this->minutesOf($plan->work), $this->minutesOf($plan->breaks), $this->ctx()->afterLunchStartsAt);

            if ($window === null) {
                return null;
            }

            [$from, $to] = $window;
        }

        if ($timeFrom !== null) {
            $from = max($from, RelativeDateResolver::minutes($timeFrom));
        }

        if ($timeTo !== null) {
            $to = min($to, RelativeDateResolver::minutes($timeTo) + 1);
        }

        return $from < $to ? [$from, $to] : null;
    }

    /**
     * @param  list<string>  $staffIds
     * @return array<string, array<string, StaffDay>> майстер → дата → день
     */
    private function plans(LocalDateRange $range, array $staffIds): array
    {
        $plans = [];

        foreach ($this->calendars->build($this->ctx()->tenant, $range, array_values(array_unique($staffIds)))->days as $day) {
            foreach ($day->staff as $staffDay) {
                $plans[$staffDay->staffId][$day->date] = $staffDay;
            }
        }

        return $plans;
    }

    /**
     * @param  list<TimeRange>  $ranges
     * @return list<array{int, int}>
     */
    private function minutesOf(array $ranges): array
    {
        return array_map(fn (TimeRange $r): array => [
            $this->dates()->minutesOf($r->start),
            $this->dates()->minutesOf($r->end) ?: 24 * 60,
        ], $ranges);
    }

    /**
     * @param  list<TimeRange>  $ranges
     * @return list<array{int, int}>
     */
    private function stamps(array $ranges): array
    {
        return array_map(static fn (TimeRange $r): array => [$r->start->getTimestamp(), $r->end->getTimestamp()], $ranges);
    }
}
