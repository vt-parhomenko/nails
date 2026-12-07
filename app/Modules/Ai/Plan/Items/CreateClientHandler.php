<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Clients\Actions\CreateClient;
use App\Modules\Clients\Data\NewClient;
use App\Modules\Scheduling\Contracts\Availability;
use App\Platform\Audit\ActorKind;
use Throwable;

/**
 * create_client (propose_create_client, арх. 8.5.3, 8.5.5 п. 8): та сама CreateClient, що й POST /clients; телефон,
 * що вже є в іншої клієнтки, — conflict. Нова клієнтка відкатом не видаляється (видалення клієнтів немає, лише
 * стирання ПД на запит).
 */
final class CreateClientHandler extends Handler
{
    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly CreateClient $create,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        return ['dates' => [], 'schedule' => false];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        return ['name' => (string) $item->stringParam('name'), 'phone_tail' => AgentText::phoneTail($item->stringParam('phone'))];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        try {
            $id = $this->create->handle(
                $run->db,
                $run->tenantId(),
                new NewClient((string) $item->stringParam('name'), $item->stringParam('phone'), $item->stringParam('note')),
                ActorKind::MasterAgent,
                $run->member->staffId,
                $run->member->userId,
            );
        } catch (Throwable $e) {
            throw $this->rejection($run, $e);
        }

        return new ItemOutcome(result: ['client_id' => $id]);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $tail = is_string($p['phone_tail'] ?? null) ? ' · '.$p['phone_tail'] : '';

        return [
            Blocks::header((string) __('agent.plan.client_header')),
            Blocks::lines(array_values(array_filter([self::text($p, 'name').$tail, $item->stringParam('note')]))),
            ...ItemCards::problem($item),
            ...ItemCards::warnings($item),
        ];
    }

    public function summary(PlanItem $item): string
    {
        return (string) __('agent.plan.client_summary', ['name' => self::text($item->preview(), 'name')]);
    }
}
