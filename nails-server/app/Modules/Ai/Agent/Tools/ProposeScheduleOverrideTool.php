<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\ToolError;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Modules\Scheduling\Data\StaffDay;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\TimeRange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Connection;

/**
 * propose_schedule_override (арх. 4.4, 8.5.3, 8.5.7 сценарій 1) → по пункту на кожну дату (окрема група): робочі
 * інтервали — set_schedule_override (виняток replace), вихідний — set_day_off. Перерви, якщо модель їх не назвала,
 * беруться з чинного розкладу дати, якщо вміщуються в нові години («обід 13–14 з шаблону»). Дні, що вже такі (вихідний
 * у вихідний), пропускаються. inferred — день, якого майстер не назвала («вівторка в переліку немає — вихідний» [П]).
 * Записи не скасовуються: конфлікти — попередження в картці.
 */
final class ProposeScheduleOverrideTool extends ProposalTool
{
    private const int MAX_DAYS = 31;

    public function __construct(ToolKit $kit, private readonly StaffCalendars $calendars)
    {
        parent::__construct($kit);
    }

    public function name(): string
    {
        return 'propose_schedule_override';
    }

    public function description(): string
    {
        return 'Запропонувати розклад на конкретні дати (майстер підтвердить у картці, кожен день окремо). days: [{date, intervals:[{start,end}], breaks?:[{start,end}], day_off?, inferred?}]. Без breaks перерви (обід) беруться з чинного розкладу дати. День, якого майстер не назвала в переліку на тиждень, — day_off з inferred=true. Записів не скасовує.';
    }

    public function schema(JsonSchema $schema): array
    {
        $interval = $schema->object([
            'start' => $schema->string()->description('HH:MM')->required(),
            'end' => $schema->string()->description('HH:MM')->required(),
        ]);

        return [
            'days' => $schema->array()->items($schema->object([
                'date' => $schema->string()->description('YYYY-MM-DD')->required(),
                'day_off' => $schema->boolean(),
                'intervals' => $schema->array()->items($interval)->description('Робочі години'),
                'breaks' => $schema->array()->items($interval)->description('Перерви; без поля — з чинного розкладу'),
                'inferred' => $schema->boolean()->description('true — день не назвали, висновок агента'),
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
        $staffId = (string) $this->staffFor($db, $arguments);
        $days = array_values(array_filter((array) ($arguments['days'] ?? []), 'is_array'));

        if ($days === [] || count($days) > self::MAX_DAYS) {
            throw ToolError::invalid('days: 1–'.self::MAX_DAYS.' days are required');
        }

        $parsed = [];

        foreach ($days as $day) {
            $date = (string) $this->date($day, 'date');
            $work = $this->intervals($day['intervals'] ?? [], 'intervals');
            $parsed[$date] = [
                'day_off' => self::bool($day, 'day_off') || $work === [],
                'work' => $work,
                'breaks' => array_key_exists('breaks', $day) && $day['breaks'] !== null ? $this->intervals($day['breaks'], 'breaks') : null,
                'inferred' => self::bool($day, 'inferred'),
            ];
        }

        ksort($parsed);
        $dates = array_keys($parsed);
        $calendar = $this->calendars->build($this->ctx()->tenant, LocalDateRange::fromStrings($dates[0], $dates[count($dates) - 1]), [$staffId]);
        $current = [];

        foreach ($calendar->days as $calendarDay) {
            $current[$calendarDay->date] = $calendarDay->staff[0];
        }

        $items = [];

        foreach ($parsed as $date => $day) {
            $now = $current[$date] ?? null;

            if ($day['day_off']) {
                if ($now !== null && $now->work === []) {
                    continue;
                }

                $items[] = new PlanItem(null, 0, '', PlanItemType::SetDayOff, array_filter([
                    'staff_id' => $staffId, 'date' => $date, 'inferred' => $day['inferred'] ?: null,
                ], static fn (mixed $v): bool => $v !== null));

                continue;
            }

            $items[] = new PlanItem(null, 0, '', PlanItemType::SetScheduleOverride, array_filter([
                'staff_id' => $staffId,
                'date' => $date,
                'work' => $day['work'],
                'breaks' => $day['breaks'] ?? $this->breaksWithin($now, $day['work']),
                'inferred' => $day['inferred'] ?: null,
            ], static fn (mixed $v): bool => $v !== null));
        }

        if ($items === []) {
            throw new ToolError('nothing_to_propose', (string) __('agent.tools.schedule_unchanged'));
        }

        return $items;
    }

    /**
     * Перерви чинного розкладу дати, що повністю вміщуються в нові робочі інтервали.
     *
     * @param  list<array{start: string, end: string}>  $work
     * @return list<array{start: string, end: string}>
     */
    private function breaksWithin(?StaffDay $day, array $work): array
    {
        $breaks = [];

        foreach ($day === null ? [] : $day->breaks as $break) {
            /** @var TimeRange $break */
            $start = $this->clock($break->start);
            $end = $this->clock($break->end);

            foreach ($work as $interval) {
                if ($interval['start'] <= $start && $end <= $interval['end']) {
                    $breaks[] = ['start' => $start, 'end' => $end];

                    break;
                }
            }
        }

        return $breaks;
    }
}
