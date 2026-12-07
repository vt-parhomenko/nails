<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Agent\Tools\AskClarificationTool;
use App\Modules\Ai\Agent\Tools\CheckSlotTool;
use App\Modules\Ai\Agent\Tools\DraftBroadcastTool;
use App\Modules\Ai\Agent\Tools\FindClientsTool;
use App\Modules\Ai\Agent\Tools\FindFreeSlotsTool;
use App\Modules\Ai\Agent\Tools\GetAppointmentsTool;
use App\Modules\Ai\Agent\Tools\GetBookingRulesTool;
use App\Modules\Ai\Agent\Tools\GetClientTool;
use App\Modules\Ai\Agent\Tools\GetDayTool;
use App\Modules\Ai\Agent\Tools\GetRecentActionsTool;
use App\Modules\Ai\Agent\Tools\GetScheduleTool;
use App\Modules\Ai\Agent\Tools\GetServicesTool;
use App\Modules\Ai\Agent\Tools\GetStatsTool;
use App\Modules\Ai\Agent\Tools\MasterTool;
use App\Modules\Ai\Agent\Tools\ProposeBlockClientTool;
use App\Modules\Ai\Agent\Tools\ProposeBlockTimeTool;
use App\Modules\Ai\Agent\Tools\ProposeBookingTool;
use App\Modules\Ai\Agent\Tools\ProposeBulkCancelTool;
use App\Modules\Ai\Agent\Tools\ProposeCancelTool;
use App\Modules\Ai\Agent\Tools\ProposeCreateClientTool;
use App\Modules\Ai\Agent\Tools\ProposeDayOffTool;
use App\Modules\Ai\Agent\Tools\ProposeRescheduleTool;
use App\Modules\Ai\Agent\Tools\ProposeScheduleOverrideTool;
use App\Modules\Ai\Agent\Tools\ProposeUndoLastTool;
use App\Modules\Ai\Agent\Tools\ProposeWeeklyTemplateTool;
use App\Modules\Ai\Agent\Tools\RemovePlanItemTool;
use App\Modules\Ai\Agent\Tools\ToolKit;
use App\Modules\Ai\Support\PromptSize;
use Illuminate\Contracts\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\ObjectSchema;

/**
 * Інструменти агента майстра на один хід (арх. 8.5.3): читання (1.5.5, get_recent_actions — 1.5.6) виконуються одразу;
 * пропозиції (propose_*, draft_broadcast, remove_plan_item — 1.5.6) лише додають пункти в чернетку плану з пробним
 * прогоном, а ask_clarification ставить уточнювальне питання. Кожен інструмент отримує ToolKit ходу; залежності —
 * контракти й Actions модулів із контейнера.
 */
final readonly class MasterToolset
{
    /** @var list<class-string<MasterTool>> */
    public const array TOOLS = [
        GetDayTool::class,
        GetScheduleTool::class,
        FindFreeSlotsTool::class,
        CheckSlotTool::class,
        FindClientsTool::class,
        GetClientTool::class,
        GetAppointmentsTool::class,
        GetServicesTool::class,
        GetBookingRulesTool::class,
        GetStatsTool::class,
        GetRecentActionsTool::class,
        ProposeBookingTool::class,
        ProposeRescheduleTool::class,
        ProposeCancelTool::class,
        ProposeBulkCancelTool::class,
        ProposeScheduleOverrideTool::class,
        ProposeDayOffTool::class,
        ProposeBlockTimeTool::class,
        ProposeWeeklyTemplateTool::class,
        ProposeCreateClientTool::class,
        ProposeBlockClientTool::class,
        DraftBroadcastTool::class,
        ProposeUndoLastTool::class,
        RemovePlanItemTool::class,
        AskClarificationTool::class,
    ];

    public function __construct(private Container $container) {}

    /**
     * @return list<MasterTool>
     */
    public function make(ToolKit $kit): array
    {
        return array_map(fn (string $class): MasterTool => $this->container->make($class, ['kit' => $kit]), self::TOOLS);
    }

    /**
     * Версія набору інструментів (agent_turns.tools_version): хеш назв, описів і схем — зміна схеми видна в журналі
     * ходів і в evals (арх. 8.10).
     *
     * @param  list<MasterTool>  $tools
     */
    public static function version(array $tools): string
    {
        $definitions = array_map(static fn (MasterTool $tool): array => [
            $tool->name(),
            $tool->description(),
            (new ObjectSchema($tool->schema(new JsonSchemaTypeFactory)))->toSchema(),
        ], $tools);

        return substr(hash('sha256', PromptSize::json($definitions)), 0, 12);
    }
}
