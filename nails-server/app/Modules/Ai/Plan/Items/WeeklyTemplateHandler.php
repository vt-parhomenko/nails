<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Scheduling\Actions\SetWeeklyTemplate;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\LocalDateRange;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * set_weekly_template (propose_weekly_template, арх. 4.4, 8.5.3): загальний тижневий графік з дати — та сама
 * SetWeeklyTemplate, що й PUT /staff/{id}/schedule/templates. Записи не скасовуються: записи наступних 30 днів поза
 * новим графіком — warning. На етапі 1 не відкочується (відновлення версій шаблону — окрема дія, якої ще немає, арх. 19).
 */
final class WeeklyTemplateHandler extends Handler
{
    private const int CHECK_DAYS = 30;

    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly StaffCalendars $calendars,
        private readonly SetWeeklyTemplate $set,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        return ['dates' => [(string) $item->stringParam('staff_id') => []], 'schedule' => true];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $from = (string) $item->stringParam('effective_from');
        $week = LocalDateRange::fromStrings($from, CarbonImmutable::parse($from, 'UTC')->addDays(6)->toDateString());
        $before = [];

        foreach ($this->calendars->build($run->tenant, $week, [(string) $item->stringParam('staff_id')])->days as $day) {
            $staffDay = $day->staff[0];
            $before[CarbonImmutable::parse($day->date, 'UTC')->dayOfWeekIso] = $staffDay->work === []
                ? (string) __('agent.prompt.day_off')
                : AgentText::workDay($staffDay->work, $staffDay->breaks, $run->timezone());
        }

        $after = [];

        foreach (range(1, 7) as $weekday) {
            $work = $this->spans($item, $weekday, 'work');
            $breaks = $this->spans($item, $weekday, 'breaks');
            $after[$weekday] = $work === [] ? (string) __('agent.prompt.day_off')
                : implode(', ', $work).($breaks === [] ? '' : ', '.__('agent.prompt.breaks', ['breaks' => implode(', ', $breaks)]));
        }

        ksort($before);

        return ['effective_from' => $from, 'before' => array_values($before), 'after' => array_values($after)];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        $staffId = (string) $item->stringParam('staff_id');
        $from = (string) $item->stringParam('effective_from');
        $intervals = [];

        foreach ((array) $item->param('weekdays') as $day) {
            if (! is_array($day) || ! is_int($day['weekday'] ?? null)) {
                continue;
            }

            foreach (['work' => IntervalKind::Work, 'breaks' => IntervalKind::Break] as $key => $kind) {
                foreach ((array) ($day[$key] ?? []) as $interval) {
                    if (is_array($interval) && is_string($interval['start'] ?? null) && is_string($interval['end'] ?? null)) {
                        $intervals[] = new ScheduleInterval($day['weekday'], $interval['start'], $interval['end'], $kind);
                    }
                }
            }
        }

        try {
            $this->set->handle($run->db, $run->tenantId(), $staffId, $from, $intervals, ActorKind::MasterAgent, $run->member->staffId, $run->member->userId);
        } catch (Throwable $e) {
            throw $this->rejection($run, $e);
        }

        $range = LocalDateRange::fromStrings($from, CarbonImmutable::parse($from, 'UTC')->addDays(self::CHECK_DAYS - 1)->toDateString());
        $outside = array_values(array_filter($this->appointments->digests($run->member, new AppointmentDigestQuery(
            from: $range->startsAt($run->timezone()),
            to: $range->endsAt($run->timezone()),
            staffId: $staffId,
            statuses: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            limit: AppointmentDigestQuery::MAX_LIMIT,
        )), fn (AppointmentDigest $a): bool => ! $this->availability->withinWorkingHours($staffId, $a->startsAt, max(1, intdiv($a->endsAt->getTimestamp() - $a->startsAt->getTimestamp(), 60)))));

        $warnings = $outside === [] ? [] : [['code' => 'appointments_outside', 'text' => (string) __('agent.plan.warning.appointments_outside', [
            'list' => implode(', ', array_map(static fn (AppointmentDigest $a): string => AgentText::shortName($a->clientName).' '.AgentText::date($run->localDate($a->startsAt)).' '.$run->clock($a->startsAt), array_slice($outside, 0, 10))),
        ])]];

        return new ItemOutcome($warnings);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $before = array_values((array) ($p['before'] ?? []));
        $after = array_values((array) ($p['after'] ?? []));
        $blocks = [Blocks::header((string) __('agent.plan.template_header', ['date' => self::date(self::text($p, 'effective_from'))]))];

        foreach (range(1, 7) as $weekday) {
            $blocks[] = Blocks::diffRow(AgentText::weekday($weekday), (string) ($before[$weekday - 1] ?? ''), (string) ($after[$weekday - 1] ?? ''));
        }

        return [...$blocks, ...ItemCards::problem($item), ...ItemCards::warnings($item)];
    }

    public function summary(PlanItem $item): string
    {
        return (string) __('agent.plan.template_header', ['date' => self::date(self::text($item->preview(), 'effective_from'))]);
    }

    /**
     * @return list<string>
     */
    private function spans(PlanItem $item, int $weekday, string $key): array
    {
        $spans = [];

        foreach ((array) $item->param('weekdays') as $day) {
            if (is_array($day) && ($day['weekday'] ?? null) === $weekday) {
                foreach ((array) ($day[$key] ?? []) as $interval) {
                    if (is_array($interval)) {
                        $spans[] = ($interval['start'] ?? '').'–'.($interval['end'] ?? '');
                    }
                }
            }
        }

        return $spans;
    }
}
