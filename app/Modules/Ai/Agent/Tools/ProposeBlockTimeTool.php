<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_block_time (арх. 4.4, 8.5.3) → block_time: разова особиста перерва на дату (виняток add_break).
 */
final class ProposeBlockTimeTool extends ProposalTool
{
    public function name(): string
    {
        return 'propose_block_time';
    }

    public function description(): string
    {
        return 'Запропонувати особисту перерву (зайнятість) на дату: start–end, label — для себе («лікар»).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('YYYY-MM-DD')->required(),
            'start' => $schema->string()->description('HH:MM')->required(),
            'end' => $schema->string()->description('HH:MM')->required(),
            'label' => $schema->string(),
            'master_ref' => $schema->string()->description('ref майстра студії; лише для власниці студії'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_schedule');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $interval = $this->intervals([['start' => $arguments['start'] ?? null, 'end' => $arguments['end'] ?? null]], 'start/end');

        return [new PlanItem(null, 0, '', PlanItemType::BlockTime, array_filter([
            'staff_id' => (string) $this->staffFor($db, $arguments),
            'date' => (string) $this->date($arguments, 'date'),
            'work' => $interval,
            'label' => self::string($arguments, 'label', 100),
        ], static fn (mixed $v): bool => $v !== null))];
    }
}
