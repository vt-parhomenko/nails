<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Scheduling\Actions\CreateScheduleException;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\NewScheduleException;
use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\ExceptionSource;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\LocalDateRange;
use Throwable;

/**
 * Зміна розкладу на одну дату (арх. 4.4, 8.5.3, 8.5.7 сценарії 1 і 5): set_schedule_override — виняток replace з
 * робочими інтервалами й перервами; set_day_off — day_off; block_time — add_break (особиста перерва). Один пункт — одна
 * дата: вимкнений у картці день винятку не отримує й лишається за шаблоном, а відкат зачіпає лише свій день. Виконує
 * CreateScheduleException (ексклюзивний lock розкладу, журнал, calendar_version++). Записи не скасовуються: записи дня,
 * що опиняються поза новим робочим часом, — warning («2 записи лишаються, нові записи закриваються»).
 */
final class ScheduleDayHandler extends Handler
{
    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly StaffCalendars $calendars,
        private readonly CreateScheduleException $create,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        return ['dates' => [(string) $item->stringParam('staff_id') => [(string) $item->stringParam('date')]], 'schedule' => true];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $date = (string) $item->stringParam('date');
        $staffId = (string) $item->stringParam('staff_id');
        $day = $this->calendars->build($run->tenant, LocalDateRange::fromStrings($date, $date), [$staffId])->days[0]->staff[0];

        return [
            'date' => $date,
            'before' => $day->work === [] ? (string) __('agent.prompt.day_off') : AgentText::workDay($day->work, $day->breaks, $run->timezone()),
            'after' => self::after($item),
        ];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        $date = (string) $item->stringParam('date');
        $staffId = (string) $item->stringParam('staff_id');
        $mode = match ($item->type) {
            PlanItemType::SetDayOff => ExceptionMode::DayOff,
            PlanItemType::BlockTime => ExceptionMode::AddBreak,
            default => ExceptionMode::Replace,
        };
        $intervals = match ($mode) {
            ExceptionMode::DayOff => [],
            ExceptionMode::AddBreak => self::intervals($item->param('work'), IntervalKind::Break),
            default => [...self::intervals($item->param('work'), IntervalKind::Work), ...self::intervals($item->param('breaks'), IntervalKind::Break)],
        };

        try {
            $exceptionId = $this->create->handle(
                $run->db,
                $run->tenantId(),
                $staffId,
                new NewScheduleException($date, $date, $mode, $intervals, $item->stringParam('label'), ExceptionSource::Agent),
                ActorKind::MasterAgent,
                $run->member->staffId,
                $run->member->userId,
            );
        } catch (Throwable $e) {
            throw $this->rejection($run, $e);
        }

        $outside = $this->outsideHours($run, $staffId, $date);
        $warnings = [];

        if ($outside !== [] && $mode === ExceptionMode::DayOff) {
            $warnings[] = ['code' => 'appointments_remain', 'text' => (string) trans_choice('agent.plan.warning.appointments_remain', count($outside), ['list' => $this->appointmentList($run, $outside)])];
        } elseif ($outside !== []) {
            $warnings[] = ['code' => 'appointments_outside', 'text' => (string) __('agent.plan.warning.appointments_outside', ['list' => $this->appointmentList($run, $outside)])];
        }

        return new ItemOutcome($warnings, result: ['exception_id' => $exceptionId]);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $label = self::date(self::text($p, 'date'), true);
        $blocks = $item->type === PlanItemType::BlockTime
            ? [Blocks::header((string) __('agent.plan.block_time_header')), Blocks::lines([$label.': '.self::text($p, 'after')])]
            : [Blocks::diffRow($label, self::text($p, 'before'), self::text($p, 'after'))];

        if ($item->param('inferred') === true) {
            $blocks[] = Blocks::lines([(string) __('agent.plan.inferred_day_off')]);
        }

        $blocks[] = Blocks::toggle('enabled', (string) __('agent.plan.apply_day'), $item->enabled);

        return [...$blocks, ...ItemCards::problem($item), ...ItemCards::warnings($item)];
    }

    public function summary(PlanItem $item): string
    {
        $p = $item->preview();

        return self::date(self::text($p, 'date'), true).': '.self::text($p, 'after');
    }

    /** «10:00–18:00, перерва 13:00–14:00», «вихідний», «перерва 14:00–15:00 (лікар)». */
    private static function after(PlanItem $item): string
    {
        $spans = static fn (mixed $list): array => array_map(
            static fn (array $i): string => ($i['start'] ?? '').'–'.($i['end'] ?? ''),
            array_values(array_filter((array) $list, 'is_array')),
        );

        return match ($item->type) {
            PlanItemType::SetDayOff => (string) __('agent.prompt.day_off'),
            PlanItemType::BlockTime => (string) __('agent.prompt.breaks', ['breaks' => implode(', ', $spans($item->param('work')))])
                .(($label = $item->stringParam('label')) === null ? '' : " ({$label})"),
            default => implode(', ', $spans($item->param('work')))
                .($spans($item->param('breaks')) === [] ? '' : ', '.__('agent.prompt.breaks', ['breaks' => implode(', ', $spans($item->param('breaks')))])),
        };
    }

    /**
     * @return list<ScheduleInterval>
     */
    private static function intervals(mixed $list, IntervalKind $kind): array
    {
        $intervals = [];

        foreach ((array) $list as $interval) {
            if (is_array($interval) && is_string($interval['start'] ?? null) && is_string($interval['end'] ?? null)) {
                $intervals[] = new ScheduleInterval(null, $interval['start'], $interval['end'], $kind);
            }
        }

        return $intervals;
    }
}
