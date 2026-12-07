<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Clients\Actions\BlockClient;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Scheduling\Contracts\Availability;
use App\Platform\Audit\ActorKind;
use Throwable;

/**
 * block_client (propose_block_client, арх. 8.5.3): чорний список голосом — лише через картку, та сама BlockClient, що й
 * POST /clients/{id}/block. Відкат — UnblockClient.
 */
final class BlockClientHandler extends Handler
{
    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly ClientDirectory $clients,
        private readonly BlockClient $block,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        return ['dates' => [], 'schedule' => false];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $client = $this->clients->view($run->member, (string) $item->stringParam('client_id'))
            ?? throw ItemRejected::conflict('not_found', (string) __('agent.plan.problem.client_not_found'));

        return ['name' => $client->displayName, 'blocked' => $client->blockedAt !== null];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        if (($preview['blocked'] ?? false) === true) {
            throw ItemRejected::conflict('already_blocked', (string) __('agent.plan.problem.already_blocked'));
        }

        try {
            $this->block->handle($run->db, $run->tenantId(), (string) $item->stringParam('client_id'), $item->stringParam('reason'), ActorKind::MasterAgent, $run->member->staffId, $run->member->userId);
        } catch (Throwable $e) {
            throw $this->rejection($run, $e);
        }

        return new ItemOutcome(result: ['client_id' => $item->stringParam('client_id')]);
    }

    public function blocks(PlanItem $item): array
    {
        return [
            Blocks::header((string) __('agent.plan.block_client_header')),
            Blocks::lines(array_values(array_filter([self::text($item->preview(), 'name'), $item->stringParam('reason')]))),
            ...ItemCards::problem($item),
            ...ItemCards::warnings($item),
        ];
    }

    public function summary(PlanItem $item): string
    {
        return (string) __('agent.plan.block_client_summary', ['name' => self::text($item->preview(), 'name')]);
    }
}
