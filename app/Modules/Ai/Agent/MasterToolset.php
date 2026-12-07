<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Agent\Tools\CheckSlotTool;
use App\Modules\Ai\Agent\Tools\FindClientsTool;
use App\Modules\Ai\Agent\Tools\FindFreeSlotsTool;
use App\Modules\Ai\Agent\Tools\GetAppointmentsTool;
use App\Modules\Ai\Agent\Tools\GetBookingRulesTool;
use App\Modules\Ai\Agent\Tools\GetClientTool;
use App\Modules\Ai\Agent\Tools\GetDayTool;
use App\Modules\Ai\Agent\Tools\GetScheduleTool;
use App\Modules\Ai\Agent\Tools\GetServicesTool;
use App\Modules\Ai\Agent\Tools\GetStatsTool;
use App\Modules\Ai\Agent\Tools\MasterTool;
use App\Modules\Ai\Agent\Tools\ToolKit;
use App\Modules\Ai\Support\PromptSize;
use Illuminate\Contracts\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\ObjectSchema;

/**
 * Інструменти агента майстра на один хід (арх. 8.5.3; задача 1.5.5): читання — виконуються одразу. Пропозиції
 * (propose_*, draft_broadcast, remove_plan_item, ask_clarification) додає 1.5.6, get_recent_actions — разом із планами
 * (1.5.6). Кожен інструмент отримує ToolKit ходу; залежності — контракти модулів із контейнера.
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
