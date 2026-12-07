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
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * check_slot (арх. 8.5.3, 8.5.5): чи можна записати на дату й час — вільно, поза графіком, з якими записами конфлікт
 * (a_ref, клієнтка, час) і до трьох найближчих вільних слотів тієї ж послуги (той самий рушій вікон, 14 днів).
 * Записати поверх зайнятого не можна (exclusion constraint), поза графіком — лише з явною згодою майстра.
 * «О шостій», «на три» (ambiguous_hour) — RelativeDateResolver::hourOnClock: той варіант, що в робочих годинах дати.
 */
final class CheckSlotTool extends MasterTool
{
    /** Скільки найближчих альтернатив і в скількох днях шукати (як у Booking\Support\SlotAlternatives). */
    private const int ALTERNATIVES = 3;

    private const int SEARCH_DAYS = 14;

    public function __construct(
        ToolKit $kit,
        private readonly Availability $availability,
        private readonly StaffCalendars $calendars,
        private readonly StaffAppointments $appointments,
    ) {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'check_slot';
    }

    public function description(): string
    {
        return 'Перевірити конкретні дату й час для послуги (service_refs) чи тривалості: вільно чи ні, чи поза графіком, конфлікти із записами і до 3 найближчих вільних слотів. Якщо майстер назвав годину без ранку/вечора («на шосту», «о третій») — передай ambiguous_hour=true, сервер обере варіант у робочих годинах.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Дата YYYY-MM-DD')->required(),
            'time' => $schema->string()->description('Час початку HH:MM (24 год)')->required(),
            'ambiguous_hour' => $schema->boolean()->description('true, якщо годину названо без уточнення ранок/вечір'),
            'service_refs' => $schema->array()->items($schema->string())->description('ref послуг: основна чи комбо першою, далі додаткові'),
            'duration_min' => $schema->integer()->min(5)->max(720)->description('Тривалість у хвилинах, якщо послугу не названо'),
            'master_ref' => $schema->string()->description('ref майстра студії (m1…); лише для власниці студії'),
            'exclude_appointment_ref' => $schema->string()->description('a_ref запису, який переносимо (його час вважається вільним)'),
        ];
    }

    protected function statusText(array $arguments): ?string
    {
        $date = self::string($arguments, 'date', 10);
        $time = self::string($arguments, 'time', 5);

        return $date === null || $time === null ? null : (string) __('agent.status.check_slot', ['date' => self::dateText($date), 'time' => $time]);
    }

    protected function run(Connection $db, array $arguments): array
    {
        $staffId = (string) $this->staffFor($db, $arguments);
        $date = (string) $this->date($arguments, 'date');
        $time = (string) $this->time($arguments, 'time');
        $range = LocalDateRange::fromStrings($date, $date);
        $plan = $this->calendars->build($this->ctx()->tenant, $range, [$staffId])->days[0]->staff[0];
        $exclude = isset($arguments['exclude_appointment_ref']) && $arguments['exclude_appointment_ref'] !== ''
            ? $this->resolve($db, AgentRefType::Appointment, $arguments['exclude_appointment_ref'])
            : null;
        $resolvedFromSpoken = null;

        if (self::bool($arguments, 'ambiguous_hour')) {
            $minutes = RelativeDateResolver::minutes($time);
            $work = array_map(fn (TimeRange $r): array => [$this->dates()->minutesOf($r->start), $this->dates()->minutesOf($r->end) ?: 24 * 60], $plan->work);
            $resolvedFromSpoken = $this->dates()->hourOnClock(intdiv($minutes, 60), $minutes % 60, $work)['time'];
            $time = $resolvedFromSpoken;
        }

        $serviceIds = $this->serviceIds($db, $arguments['service_refs'] ?? null);
        [$duration, $before, $after, $service, $query] = $this->spec($db, $serviceIds, $staffId, $date, $exclude, $arguments);

        $start = $this->dates()->at($date, $time);
        $end = $start->addMinutes($duration);
        $outside = ! $this->availability->withinWorkingHours($staffId, $start, $duration);
        $span = [$start->getTimestamp() - $before * 60, $end->getTimestamp() + $after * 60];
        $tz = $this->ctx()->timezone();

        $digests = $this->appointments->digests($this->ctx()->member, new AppointmentDigestQuery(
            from: $range->startsAt($tz)->subDay(),
            to: $range->endsAt($tz)->addDay(),
            staffId: $staffId,
            limit: AppointmentDigestQuery::MAX_LIMIT,
        ));
        $conflicts = array_values(array_filter($digests, static fn (AppointmentDigest $a): bool => $a->status->occupiesSlot() && $a->id !== $exclude
            && Gaps::overlaps($span, [$a->startsAt->getTimestamp() - $a->bufferBeforeMin * 60, $a->endsAt->getTimestamp() + $a->bufferAfterMin * 60])));
        $alternatives = $conflicts === [] && ! $outside ? [] : $this->alternatives($query, $start);

        $conflictRows = array_map(fn (AppointmentDigest $a): array => [
            'a_ref' => $this->ref($db, AgentRefType::Appointment, $a->id),
            'client' => ['c_ref' => $this->ref($db, AgentRefType::Client, $a->clientId), 'name' => $a->clientName],
            'start' => $this->clock($a->startsAt),
            'end' => $this->clock($a->endsAt),
        ], $conflicts);

        $this->presentCheck($date, $time, $service ?? AgentText::duration($duration), $conflicts, $outside, $alternatives, $staffId, $serviceIds);

        return array_filter([
            'date' => $date,
            'time' => $time,
            'end' => $this->clock($end),
            'resolved_from_spoken_hour' => $resolvedFromSpoken,
            'service' => $service,
            'duration_min' => $duration,
            'master_ref' => $this->masterRef($db, $staffId),
            'free' => $conflicts === [],
            'outside_hours' => $outside,
            'conflicts' => $conflictRows,
            'nearest_alternatives' => array_map(fn (array $slot): array => [
                'date' => $this->localDate($slot['start']),
                'time' => $this->clock($slot['start']),
                'recommended' => $slot['recommended'],
            ], $alternatives),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Тривалість, буфери, назва послуги й запит вікон для альтернатив.
     *
     * @param  list<string>  $serviceIds
     * @param  array<string, mixed>  $arguments
     * @return array{int, int, int, string|null, AvailabilityQuery|null}
     */
    private function spec(Connection $db, array $serviceIds, string $staffId, string $date, ?string $exclude, array $arguments): array
    {
        if ($serviceIds === []) {
            $duration = self::int($arguments, 'duration_min', 0, 0, 720);

            return $duration < 5
                ? throw new ToolError('service_required', (string) __('agent.tools.service_required'))
                : [$duration, 0, 0, null, null];
        }

        $query = new AvailabilityQuery(
            staffId: $staffId,
            serviceId: $serviceIds[0],
            from: $date,
            to: $date,
            audience: Audience::Staff,
            now: $this->ctx()->now,
            addonIds: array_slice($serviceIds, 1),
            excludeAppointmentId: $exclude,
        );
        $spec = $this->availability->serviceSpec($query)
            ?? throw new ToolError('service_unavailable', (string) __('agent.tools.service_unavailable', ['details' => 'staff does not perform it or it is inactive']));
        $names = array_map(static fn ($service): string => $service->name, $spec->services);

        return [$spec->durationMin, $spec->bufferBeforeMin, $spec->bufferAfterMin, implode(' + ', $names) ?: null, $query];
    }

    /**
     * До трьох найближчих до бажаного моменту вільних слотів (за відстанню, потім за часом), не в минулому.
     *
     * @return list<array{start: CarbonImmutable, recommended: bool}>
     */
    private function alternatives(?AvailabilityQuery $query, CarbonImmutable $start): array
    {
        if ($query === null) {
            return [];
        }

        $from = $start->setTimezone($this->ctx()->timezone());
        $days = $this->availability->slots($query->forDates($from->toDateString(), $from->addDays(self::SEARCH_DAYS - 1)->toDateString()));
        $now = $this->ctx()->now->getTimestamp();
        $candidates = [];

        foreach ($days as $day) {
            foreach ($day->slots as $slot) {
                $at = $slot->start->getTimestamp();

                if ($at !== $start->getTimestamp() && $at >= $now) {
                    $candidates[] = ['start' => $slot->start, 'recommended' => $slot->recommended()];
                }
            }
        }

        $distance = static fn (array $c): int => abs($c['start']->getTimestamp() - $start->getTimestamp());
        usort($candidates, static fn (array $a, array $b): int => [$distance($a), $a['start']->getTimestamp()] <=> [$distance($b), $b['start']->getTimestamp()]);
        $nearest = array_slice($candidates, 0, self::ALTERNATIVES);
        usort($nearest, static fn (array $a, array $b): int => $a['start']->getTimestamp() <=> $b['start']->getTimestamp());

        return $nearest;
    }

    /**
     * @param  list<AppointmentDigest>  $conflicts
     * @param  list<array{start: CarbonImmutable, recommended: bool}>  $alternatives
     * @param  list<string>  $serviceIds
     */
    private function presentCheck(string $date, string $time, string $service, array $conflicts, bool $outside, array $alternatives, string $staffId, array $serviceIds): void
    {
        $title = AgentText::date($date, true).', '.$time;

        if ($conflicts !== []) {
            $text = (string) __('agent.card.check_conflict', [
                'time' => $time,
                'conflicts' => implode(', ', array_map(fn (AppointmentDigest $a): string => (string) __('agent.card.conflict', [
                    'time' => $this->clock($a->startsAt),
                    'client' => AgentText::shortName($a->clientName),
                ]), $conflicts)),
            ]);
            $this->present(['type' => 'warning', 'text' => $text, 'fallback_text' => $text], $title);
        } else {
            $text = (string) __($outside ? 'agent.card.check_outside' : 'agent.card.check_free', ['date' => AgentText::date($date, true), 'time' => $time, 'service' => $service]);
            $this->present(['type' => $outside ? 'warning' : 'lines', ...($outside ? ['text' => $text] : ['lines' => [$text]]), 'fallback_text' => $text], $title);
        }

        if ($alternatives !== []) {
            $label = (string) __('agent.card.alternatives');
            $mark = (string) __('agent.card.recommended_mark');
            $this->present([
                'type' => 'slot_chips',
                'label' => $label,
                'date' => null,
                'service_id' => $serviceIds[0] ?? null,
                'addon_ids' => array_slice($serviceIds, 1),
                'slots' => array_map(fn (array $slot): array => [
                    'time' => $this->clock($slot['start']),
                    'start' => $slot['start']->setTimezone($this->ctx()->timezone())->toIso8601String(),
                    'recommended' => $slot['recommended'],
                    'staff_id' => $staffId,
                ], $alternatives),
                'fallback_text' => $label.': '.implode(', ', array_map(fn (array $slot): string => AgentText::date($this->localDate($slot['start'])).' '.$this->clock($slot['start']).($slot['recommended'] ? $mark : ''), $alternatives)),
            ]);
        }
    }
}
