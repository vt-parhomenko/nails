<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Actions\CancelAppointment;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Scheduling\Contracts\Availability;
use Throwable;

/**
 * cancel_appointment (propose_cancel, propose_bulk_cancel, арх. 8.5.3, 8.5.7 сценарії 4–5): та сама CancelAppointment,
 * що й POST /appointments/{id}/cancel, з версією, яку бачила картка: запис, змінений після показу (перенесли, уже
 * скасували), дає conflict changed — під час підтвердження це 409 plan_stale зі свіжою карткою. notify_client лише
 * зберігається в історії запису: каналів на етапі 1 немає, тож картка не показує перемикача «Повідомити клієнтку», а каже
 * повідомити самій (розсилка плану дає для цього ручні дії); перемикач повернеться з outbox (2.1, арх. 9.2).
 */
final class CancelAppointmentHandler extends Handler
{
    public function __construct(StaffAppointments $appointments, Availability $availability, private readonly CancelAppointment $cancel)
    {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        $digest = $this->appointments->digest($run->member, (string) $item->stringParam('appointment_id'));

        return ['dates' => $digest === null ? [] : [$digest->staffId => [$run->localDate($digest->startsAt)]], 'schedule' => false];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $digest = $this->appointments->digest($run->member, (string) $item->stringParam('appointment_id'))
            ?? throw ItemRejected::conflict('not_found', (string) __('agent.plan.problem.not_found'));

        return [
            'client' => ['id' => $digest->clientId, 'name' => $digest->clientName],
            'date' => $run->localDate($digest->startsAt),
            'start' => $run->clock($digest->startsAt),
            'end' => $run->clock($digest->endsAt),
            'services' => implode(', ', array_column($digest->services, 'name')),
            'staff_id' => $digest->staffId,
            'status' => $digest->status->value,
        ];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        try {
            $this->cancel->handle(
                $run->db,
                $run->tenantId(),
                (string) $item->stringParam('appointment_id'),
                $run->actor(),
                CancelReason::tryFrom((string) $item->stringParam('reason')) ?? CancelReason::Other,
                expectedVersion: is_int($item->param('version')) ? $item->param('version') : null,
                notifyClient: $item->param('notify_client') === true,
            );
        } catch (Throwable $e) {
            throw $this->rejection($run, $e);
        }

        return new ItemOutcome(result: ['appointment_id' => $item->stringParam('appointment_id')]);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $name = (string) ($p['client']['name'] ?? '');

        return [
            Blocks::header((string) __('agent.plan.cancel_header')),
            Blocks::lines([
                AgentText::shortName($name).' · '.self::text($p, 'services'),
                self::date(self::text($p, 'date')).', '.self::text($p, 'start').'–'.self::text($p, 'end'),
            ]),
            Blocks::lines([(string) __('agent.plan.notify_manual')]),
            ...ItemCards::problem($item),
            ...ItemCards::warnings($item),
        ];
    }

    public function summary(PlanItem $item): string
    {
        $p = $item->preview();

        return (string) __('agent.plan.cancel_summary', [
            'name' => AgentText::shortName((string) ($p['client']['name'] ?? '')),
            'date' => self::date(self::text($p, 'date')),
            'start' => self::text($p, 'start'),
        ]);
    }

    public static function firstName(string $name): string
    {
        return preg_split('/\s+/u', trim($name), 2)[0] ?? $name;
    }
}
