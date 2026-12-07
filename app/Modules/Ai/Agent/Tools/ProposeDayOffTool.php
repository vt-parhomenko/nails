<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_day_off (арх. 8.5.3, 8.5.7 сценарій 5) → set_day_off на кожну дату періоду, що зараз робоча: закриває вільні
 * слоти, наявні записи лишаються (попередження в картці; скасувати їх — propose_bulk_cancel).
 */
final class ProposeDayOffTool extends ProposalTool
{
    public function __construct(ToolKit $kit, private readonly StaffCalendars $calendars)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'propose_day_off';
    }

    public function description(): string
    {
        return 'Запропонувати вихідний на дату чи період (до 31 дня): нові записи на ці дні закриваються, наявні лишаються (їх скасовує propose_bulk_cancel).';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()->description('YYYY-MM-DD')->required(),
            'date_to' => $schema->string()->description('Остання дата YYYY-MM-DD включно'),
            'master_ref' => $schema->string()->description('ref майстра студії; лише для власниці студії'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_schedule');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $staffId = (string) $this->staffFor($db, $arguments);
        $range = $this->range($arguments, 'date_from', 'date_to', 31);
        $items = [];

        foreach ($this->calendars->build($this->ctx()->tenant, $range, [$staffId])->days as $day) {
            if ($day->staff[0]->work !== []) {
                $items[] = new PlanItem(null, 0, '', PlanItemType::SetDayOff, ['staff_id' => $staffId, 'date' => $day->date]);
            }
        }

        if ($items === []) {
            throw new ToolError('nothing_to_propose', (string) __('agent.tools.schedule_unchanged'));
        }

        return $items;
    }
}
