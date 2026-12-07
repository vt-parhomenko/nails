<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Actions\CancelAppointment;
use App\Modules\Booking\Actions\RescheduleAppointment;
use App\Modules\Booking\Actions\RestoreAppointment;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentReschedule;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Clients\Actions\UnblockClient;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Scheduling\Actions\DeleteScheduleException;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Audit\ActorKind;
use Throwable;

/**
 * undo — зворотний пункт плану відкату (origin = undo, арх. 8.5.6): виконує action_log.inverse однієї зміни
 * відкочуваного плану тими самими Actions (CancelAppointment з причиною undo, RestoreAppointment, RescheduleAppointment,
 * DeleteScheduleException, UnblockClient). Сутність, змінену після дії кимось іншим, не чіпає — conflict з поясненням
 * (undo_conflict). Незворотні зміни (нова клієнтка, тижневий шаблон, повідомлення, які майстер надіслав сам) —
 * попередження без дії. Відкат відкату не підтримується: рядки цих пунктів у журналі незворотні.
 */
final class UndoHandler extends Handler
{
    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly ClientDirectory $clients,
        private readonly CancelAppointment $cancel,
        private readonly RestoreAppointment $restore,
        private readonly RescheduleAppointment $reschedule,
        private readonly DeleteScheduleException $deleteException,
        private readonly UnblockClient $unblock,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        $inverse = $this->inverse($item);

        return match ($inverse['op'] ?? null) {
            'appointment.cancel', 'appointment.restore', 'appointment.reschedule' => $this->appointmentScope($run, $inverse),
            'schedule_exception.delete' => ['dates' => [(string) ($inverse['staff_id'] ?? '') => [(string) ($inverse['date'] ?? '')]], 'schedule' => true],
            default => ['dates' => [], 'schedule' => false],
        };
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $inverse = $this->inverse($item);
        $op = (string) ($inverse['op'] ?? 'irreversible');

        if (str_starts_with($op, 'appointment.')) {
            $digest = $this->appointments->digest($run->member, (string) ($inverse['appointment_id'] ?? ''))
                ?? throw ItemRejected::conflict('undo_not_found', (string) __('agent.plan.problem.not_found'));
            $back = self::moment($inverse['start'] ?? null);

            return [
                'op' => $op,
                'name' => $digest->clientName,
                'date' => $run->localDate($digest->startsAt),
                'start' => $run->clock($digest->startsAt),
                'back_date' => $back === null ? null : $run->localDate($back),
                'back_start' => $back === null ? null : $run->clock($back),
                'services' => implode(', ', array_column($digest->services, 'name')),
            ];
        }

        if ($op === 'client.unblock') {
            $client = $this->clients->summaries([(string) ($inverse['client_id'] ?? '')]);

            return ['op' => $op, 'name' => reset($client) === false ? '' : reset($client)->displayName];
        }

        return ['op' => $op, 'date' => $inverse['date'] ?? null, 'note' => $item->stringParam('note')];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        $inverse = $this->inverse($item);
        $version = is_int($inverse['version'] ?? null) ? $inverse['version'] : null;
        $warnings = [];

        try {
            match ($inverse['op'] ?? null) {
                'appointment.cancel' => $this->cancel->handle($run->db, $run->tenantId(), (string) $inverse['appointment_id'], $run->actor(), CancelReason::Undo, $version),
                'appointment.restore' => $this->restore->handle($run->db, $run->tenantId(), (string) $inverse['appointment_id'], (string) $inverse['cancel_log_id'], $run->actor()),
                'appointment.reschedule' => $this->reschedule->handle($run->db, $run->tenantId(), (string) $inverse['appointment_id'], new AppointmentReschedule(
                    start: self::moment($inverse['start']) ?? throw ItemRejected::conflict('undo_changed', (string) __('agent.plan.problem.undo_changed')),
                    audience: Audience::Staff,
                    staffId: is_string($inverse['staff_id'] ?? null) ? $inverse['staff_id'] : null,
                    // Повернення туди, де запис уже був: робочий час тоді перевірено (чи погоджено поза ним).
                    outsideHoursConfirmed: true,
                    expectedVersion: $version,
                ), $run->actor()),
                'schedule_exception.delete' => $this->deleteException->handle($run->db, $run->tenantId(), (string) $inverse['staff_id'], (string) $inverse['exception_id'], ActorKind::MasterAgent, $run->member->staffId, $run->member->userId, $version),
                'client.unblock' => $this->unblock->handle($run->db, $run->tenantId(), (string) $inverse['client_id'], ActorKind::MasterAgent, $run->member->staffId, $run->member->userId),
                default => $warnings[] = ['code' => 'irreversible', 'text' => (string) __('agent.plan.warning.irreversible', ['what' => (string) ($item->stringParam('note') ?? '')])],
            };
        } catch (Throwable $e) {
            $rejected = $this->rejection($run, $e);

            throw ItemRejected::conflict(str_starts_with($rejected->problemCode, 'undo_') ? $rejected->problemCode : 'undo_'.$rejected->problemCode, self::explain($rejected), $rejected->alternatives);
        }

        if (($inverse['op'] ?? null) === 'schedule_exception.delete') {
            $outside = $this->outsideHours($run, (string) $inverse['staff_id'], (string) $inverse['date']);

            if ($outside !== []) {
                $warnings[] = ['code' => 'appointments_outside', 'text' => (string) __('agent.plan.warning.appointments_outside', ['list' => $this->appointmentList($run, $outside)])];
            }
        }

        return new ItemOutcome($warnings);
    }

    public function blocks(PlanItem $item): array
    {
        return [Blocks::lines([$this->summary($item)]), ...ItemCards::problem($item), ...ItemCards::warnings($item)];
    }

    public function summary(PlanItem $item): string
    {
        $p = $item->preview();
        $name = AgentText::shortName(self::text($p, 'name'));
        $when = ($p['date'] ?? null) === null ? '' : self::date(self::text($p, 'date')).(isset($p['start']) ? ', '.self::text($p, 'start') : '');

        return match ($p['op'] ?? null) {
            'appointment.cancel' => (string) __('agent.plan.undo.cancel', ['name' => $name, 'when' => $when]),
            'appointment.restore' => (string) __('agent.plan.undo.restore', ['name' => $name, 'when' => $when]),
            'appointment.reschedule' => (string) __('agent.plan.undo.reschedule', [
                'name' => $name,
                'when' => ($p['back_date'] ?? null) === null ? '' : self::date(self::text($p, 'back_date')).', '.self::text($p, 'back_start'),
            ]),
            'schedule_exception.delete' => (string) __('agent.plan.undo.schedule', ['date' => $when]),
            'client.unblock' => (string) __('agent.plan.undo.unblock', ['name' => $name]),
            default => (string) __('agent.plan.undo.irreversible', ['what' => self::text($p, 'note')]),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function inverse(PlanItem $item): array
    {
        $inverse = $item->param('inverse');

        return is_array($inverse) ? $inverse : [];
    }

    /**
     * @param  array<string, mixed>  $inverse
     * @return array{dates: array<string, list<string>>, schedule: bool}
     */
    private function appointmentScope(PlanRun $run, array $inverse): array
    {
        $digest = $this->appointments->digest($run->member, (string) ($inverse['appointment_id'] ?? ''));

        if ($digest === null) {
            return ['dates' => [], 'schedule' => false];
        }

        $back = self::moment($inverse['start'] ?? null);
        $dates = [$digest->staffId => [$run->localDate($digest->startsAt)]];

        if ($back !== null) {
            $staff = is_string($inverse['staff_id'] ?? null) ? $inverse['staff_id'] : $digest->staffId;
            $dates[$staff][] = $run->localDate($back);
        }

        return ['dates' => $dates, 'schedule' => false];
    }

    /** Пояснення конфлікту відкату для майстра (undo_conflict, арх. 8.5.6). */
    private static function explain(ItemRejected $rejected): string
    {
        $key = 'agent.plan.problem.'.(str_starts_with($rejected->problemCode, 'undo_') ? $rejected->problemCode : 'undo_'.$rejected->problemCode);

        return __($key) !== $key ? (string) __($key) : $rejected->text;
    }
}
