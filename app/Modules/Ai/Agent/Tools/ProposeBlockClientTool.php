<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Clients\Contracts\ClientDirectory;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_block_client (арх. 8.5.3) → block_client: чорний список голосом лише через картку.
 */
final class ProposeBlockClientTool extends ProposalTool
{
    public function __construct(ToolKit $kit, private readonly ClientDirectory $clients)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'propose_block_client';
    }

    public function description(): string
    {
        return 'Запропонувати додати клієнтку в чорний список (майстер підтвердить у картці): client_ref, reason.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_ref' => $schema->string()->required(),
            'reason' => $schema->string()->description('Причина для майстра'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_client');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $ref = $arguments['client_ref'] ?? null;
        $id = $this->resolve($db, AgentRefType::Client, $ref);

        if ($this->clients->visibleTo($this->ctx()->member, $id) === null) {
            throw ToolError::unknownRef($ref);
        }

        return [new PlanItem(null, 0, '', PlanItemType::BlockClient, array_filter([
            'client_id' => $id,
            'reason' => self::string($arguments, 'reason', 500),
        ], static fn (mixed $v): bool => $v !== null))];
    }
}
