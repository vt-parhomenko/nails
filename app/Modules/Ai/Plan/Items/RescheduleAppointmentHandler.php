<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Actions\RescheduleAppointment;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentReschedule;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Enums\Audience;
use Throwable;

/**
 * reschedule_appointment (propose_reschedule, арх. 8.5.3): та сама RescheduleAppointment (STAFF), що й
 * POST /appointments/{id}/reschedule — атомарно, UPDATE того самого рядка, з версією, яку бачила картка. Поза графіком —
 * warning (підтвердження картки — явна згода), зайнятий час — conflict з найближчими вільними вікнами. Як і в
 * скасуванні, на етапі 1 картка не має перемикача «Повідомити клієнтку» (каналів немає), а каже повідомити самій.
 */
final class RescheduleAppointmentHandler extends Handler
{
    public function __construct(StaffAppointments $appointments, Availability $availability, private readonly RescheduleAppointment $reschedule)
    {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        $digest = $this->appointments->digest($run->member, (string) $item->stringParam('appointment_id'));
        $start = self::moment($item->param('start'));

        if ($digest === null) {
            return ['dates' => [], 'schedule' => false];
        }

        return ['dates' => [$digest->staffId => array_values(array_filter([$run->localDate($digest->startsAt), $start === null ? null : $run->localDate($start)]))], 'schedule' => false];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $digest = $this->appointments->digest($run->member, (string) $item->stringParam('appointment_id'))
            ?? throw ItemRejected::conflict('not_found', (string) __('agent.plan.problem.not_found'));
        $start = self::moment($item->param('start')) ?? throw ItemRejected::conflict('invalid', (string) __('agent.plan.problem.invalid_time'));
        $minutes = intdiv($digest->endsAt->getTimestamp() - $digest->startsAt->getTimestamp(), 60);

        return [
            'client' => ['id' => $digest->clientId, 'name' => $digest->clientName],
            'services' => implode(', ', array_column($digest->services, 'name')),
            'from_date' => $run->localDate($digest->startsAt),
            'from_start' => $run->clock($digest->startsAt),
            'date' => $run->localDate($start),
            'start' => $run->clock($start),
            'end' => $run->clock($start->addMinutes($minutes)),
        ];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        $start = self::moment($item->param('start')) ?? throw ItemRejected::conflict('invalid', (string) __('agent.plan.problem.invalid_time'));
        $data = fn (bool $outside): AppointmentReschedule => new AppointmentReschedule(
            start: $start,
            audience: Audience::Staff,
            outsideHoursConfirmed: $outside,
            notifyClient: $item->param('notify_client') === true,
            expectedVersion: is_int($item->param('version')) ? $item->param('version') : null,
        );
        $warnings = [];

        try {
            try {
                $this->reschedule->handle($run->db, $run->tenantId(), (string) $item->stringParam('appointment_id'), $data(false), $run->actor());
            } catch (OutsideWorkingHours) {
                $this->reschedule->handle($run->db, $run->tenantId(), (string) $item->stringParam('appointment_id'), $data(true), $run->actor());
                $warnings[] = ['code' => 'outside_hours', 'text' => (string) __('agent.plan.warning.outside_hours')];
            }
        } catch (Throwable $e) {
            throw $this->rejection($run, $e);
        }

        return new ItemOutcome($warnings, result: ['appointment_id' => $item->stringParam('appointment_id')]);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $name = (string) ($p['client']['name'] ?? '');

        return [
            Blocks::header((string) __('agent.plan.reschedule_header', ['name' => AgentText::shortName($name)])),
            Blocks::diffRow(
                (string) __('agent.plan.time'),
                self::date(self::text($p, 'from_date')).', '.self::text($p, 'from_start'),
                self::date(self::text($p, 'date')).', '.self::text($p, 'start').'–'.self::text($p, 'end'),
            ),
            Blocks::lines([self::text($p, 'services')]),
            Blocks::lines([(string) __('agent.plan.notify_manual')]),
            ...ItemCards::problem($item, 'start'),
            ...ItemCards::warnings($item),
        ];
    }

    public function summary(PlanItem $item): string
    {
        $p = $item->preview();

        return (string) __('agent.plan.reschedule_summary', [
            'name' => AgentText::shortName((string) ($p['client']['name'] ?? '')),
            'from' => self::date(self::text($p, 'from_date')).' '.self::text($p, 'from_start'),
            'to' => self::date(self::text($p, 'date')).' '.self::text($p, 'start'),
        ]);
    }
}
