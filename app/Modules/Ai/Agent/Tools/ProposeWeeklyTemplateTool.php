<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_weekly_template (арх. 4.4, 8.5.3) → set_weekly_template: загальний графік з дати (дні тижня, яких немає, —
 * вихідні). Записів не скасовує; на етапі 1 не відкочується.
 */
final class ProposeWeeklyTemplateTool extends ProposalTool
{
    public function name(): string
    {
        return 'propose_weekly_template';
    }

    public function description(): string
    {
        return 'Запропонувати загальний тижневий графік з дати effective_from: weekdays [{weekday 1–7 (1 = понеділок), intervals, breaks}]; дні, яких немає, — вихідні. Для разових змін на конкретні дати — propose_schedule_override.';
    }

    public function schema(JsonSchema $schema): array
    {
        $interval = $schema->object([
            'start' => $schema->string()->required(),
            'end' => $schema->string()->required(),
        ]);

        return [
            'effective_from' => $schema->string()->description('YYYY-MM-DD')->required(),
            'weekdays' => $schema->array()->items($schema->object([
                'weekday' => $schema->integer()->min(1)->max(7)->required(),
                'intervals' => $schema->array()->items($interval)->required(),
                'breaks' => $schema->array()->items($interval),
            ]))->required(),
            'master_ref' => $schema->string()->description('ref майстра студії; лише для власниці студії'),
        ];
    }

    protected function statusText(array $arguments): string
    {
        return (string) __('agent.status.propose_schedule');
    }

    protected function items(Connection $db, array $arguments): array
    {
        $weekdays = [];

        foreach ((array) ($arguments['weekdays'] ?? []) as $day) {
            $weekday = is_array($day) && is_numeric($day['weekday'] ?? null) ? (int) $day['weekday'] : 0;

            if ($weekday < 1 || $weekday > 7 || isset($weekdays[$weekday])) {
                throw ToolError::invalid('weekday must be 1–7, each once');
            }

            $weekdays[$weekday] = [
                'weekday' => $weekday,
                'work' => $this->intervals($day['intervals'] ?? [], 'intervals'),
                'breaks' => $this->intervals($day['breaks'] ?? [], 'breaks'),
            ];
        }

        ksort($weekdays);

        return [new PlanItem(null, 0, '', PlanItemType::SetWeeklyTemplate, [
            'staff_id' => (string) $this->staffFor($db, $arguments),
            'effective_from' => (string) $this->date($arguments, 'effective_from'),
            'weekdays' => array_values($weekdays),
        ])];
    }
}
